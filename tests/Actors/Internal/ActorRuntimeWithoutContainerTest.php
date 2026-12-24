<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\Internal\Cache\MemoryCache;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\Actors\ActivationCountingActor;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use RuntimeException;

final class RecordingCache extends MemoryCache
{
    /** @var list<array{string, string}> */
    public static array $clearedActors = [];

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        self::$clearedActors[] = [$daprType, $actorId];
    }
}

class ActorRuntimeWithoutContainerTest extends DaprTests
{
    public function testActorTurnCommitsStateThroughDefaultFactory(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->createRuntime($this->getNewActorHandler($stack->client));
        $reference = new ActorReference('plain-1', 'TestActor');

        $result = $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value'));

        self::assertSame(['new value'], $result);
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/TestActor/plain-1/state', $request);
        $this->assertRequestBody('[{"operation":"upsert","request":{"key":"value","value":"new value"}}]', $request);
    }

    public function testActorIsActivatedOnceAndDeactivationClearsCache(): void
    {
        ActivationCountingActor::$activationCount = 0;
        RecordingCache::$clearedActors = [];
        $runtime = $this->createRuntime(
            $this->getNewActorHandler($this->getHttpClientStack([new Response(201), new Response(201)])->client),
            ActivationCountingActor::class,
        );
        $reference = new ActorReference('plain-2', 'TestActor');

        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        $second = $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame($first, $second);
        self::assertSame(1, ActivationCountingActor::$activationCount);

        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));
        self::assertSame([['TestActor', 'plain-2']], RecordingCache::$clearedActors);

        $third = $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertNotSame($first, $third);
        self::assertSame(2, ActivationCountingActor::$activationCount);
    }

    public function testFailedTurnRollsBackAndDropsTheActor(): void
    {
        $runtime = $this->createRuntime($this->getNewActorHandler($this->getHttpClientStack([])->client));
        $reference = new ActorReference('plain-3', 'TestActor');
        $first = $runtime->resolveActor($reference, fn($actor) => $actor);

        try {
            $runtime->resolveActor($reference, static function (): void {
                throw new RuntimeException('failed turn');
            });
            self::fail('The turn failure must propagate');
        } catch (RuntimeException $exception) {
            self::assertSame('failed turn', $exception->getMessage());
        }

        self::assertNotSame($first, $runtime->resolveActor($reference, fn($actor) => $actor));
    }

    public function testMissingStateDependencyIsReportedAsActorNotFound(): void
    {
        $config = new ActorConfig(['TestActor' => ActorClass::class])->cachedIn(RecordingCache::class);
        $factory = new ConstructorObjectFactory();
        $runtime = new ActorRuntime($config, new ActorStateManager($config, $factory, new NullLogger()), $factory, new NullLogger());

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Actor could not be located');

        $runtime->resolveActor(new ActorReference('plain-4', 'TestActor'), fn($actor) => $actor);
    }

    private function createRuntime(ActorHandler $handler, string $actorClass = ActorClass::class): ActorRuntime
    {
        $logger = new NullLogger();
        $config = new ActorConfig(['TestActor' => $actorClass], keepActive: true)->cachedIn(RecordingCache::class);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $handler,
            \Psr\Log\LoggerInterface::class => $logger,
        ]);

        return new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);
    }
}
