<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use Dapr\Tests\Fixtures\Actors\BrokenActorWithState;
use GuzzleHttp\Psr7\Response;
use JetBrains\PhpStorm\Pure;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ActorTestNullableApi
{
    public function set(?string $value): string;

    public function bare(string $value = 'bare'): string;
}

class ActorTestNullableActor extends \Dapr\Actors\AbstractActor implements ActorTestNullableApi
{
    public function getType(): string
    {
        return 'NullableArg';
    }

    public function set(?string $value): string
    {
        return $value === null ? 'null received' : $value;
    }

    public function bare(string $value = 'bare'): string
    {
        return $value;
    }
}

final class ActorRuntimeTest extends DaprTests
{
    /** @var list<string> */
    private array $ownedActorIds = [];

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->ownedActorIds as $id) {
            $cache = new \Dapr\Actors\Cache\FileCache(new ActorReference($id, 'TestActor'), 'cleanup');
            $cache->clearActor('TestActor', $id);
        }
        parent::tearDown();
    }

    private function actorId(): string
    {
        $id = bin2hex(random_bytes(8));
        $this->ownedActorIds[] = $id;
        return $id;
    }

    private function registerActor(string $name, string $implementation, bool $keepActive = false): void
    {
        $config = [$name => $implementation];
        $this->setOverride(ActorConfig::class, new class($config, $keepActive) extends ActorConfig {
            #[Pure]
            public function __construct(array $actors = [], bool $keepActive = false)
            {
                parent::__construct($actors, keepActive: $keepActive);
            }
        });
    }

    private function assertState(array $transactions, string $id): callable
    {
        $return = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction as $operation => $transform) {
                [$key, $value] = $transform;
                $return[] = [
                    'operation' => $operation,
                    'request' => [
                        'key' => $key,
                        'value' => $value,
                    ],
                ];
            }
        }
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $this->setOverride(ActorHandler::class, $handler);

        return function () use ($stack, $id, $return) {
            $request = $this->getLastRequest($stack);
            $this->assertRequestUri("/v1.0/actors/TestActor/$id/state", $request);
            $this->assertRequestBody(json_encode($return), $request);
        };
    }

    public function testActorRuntime(): void
    {
        $id = $this->actorId();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id,
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $result = $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->doMethod(
            $actor,
            'aFunction',
            'new value',
        ));
        $this->assertSame(['new value'], $result);
        $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->deactivateActor($actor));
        $assert();
    }

    public function testANullArgumentReachesARequiredNullableParameter(): void
    {
        $id = $this->actorId();
        $this->registerActor('NullableArg', ActorTestNullableActor::class);
        $runtime = $this->resolve(ActorRuntime::class);

        $result = $runtime->resolveActor(
            new ActorReference($id, 'NullableArg'),
            static fn($actor) => [$runtime->doMethod($actor, 'set', null), $runtime->doMethod($actor, 'bare', null)],
        );

        $this->assertSame(['null received', 'bare'], $result);
    }

    public function testActivationHookRunsOncePerActorActivation(): void
    {
        class_exists(ActorClass::class);
        \Dapr\Tests\Fixtures\Actors\ActivationCountingActor::$activationCount = 0;
        $this->registerActor('TestActor', \Dapr\Tests\Fixtures\Actors\ActivationCountingActor::class, keepActive: true);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference($this->actorId(), 'TestActor');

        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        $second = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(1, \Dapr\Tests\Fixtures\Actors\ActivationCountingActor::$activationCount);
        self::assertSame($first, $second);
        self::assertSame('ready', $second->initialized);

        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));
        $third = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(2, \Dapr\Tests\Fixtures\Actors\ActivationCountingActor::$activationCount);
        self::assertNotSame($first, $third);
    }

    public function testFailedActorTurnDoesNotRetainDirtyInstance(): void
    {
        class_exists(ActorClass::class);
        $this->registerActor('TestActor', \Dapr\Tests\Fixtures\Actors\ActivationCountingActor::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference($this->actorId(), 'TestActor');
        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        try {
            $runtime->resolveActor($reference, static function ($actor): void {
                $actor->initialized = 'dirty';
                throw new \RuntimeException('failed turn');
            });
            self::fail('Actor failure must propagate');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed turn', $exception->getMessage());
        }
        $replacement = $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertNotSame($first, $replacement);
        self::assertSame('ready', $replacement->initialized);
    }

    public function testActorNotFound(): void
    {
        $this->registerActor('TestActor', ActorClass::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $runtime->resolveActor(new ActorReference('1', 'NonExistent'), fn($actor) => null);
    }

    public function testActorStateResolutionFailure(): void
    {
        $this->registerActor('BrokenState', BrokenActorWithState::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Actor could not be located');
        $runtime->resolveActor(new ActorReference('1', 'BrokenState'), fn($actor) => null);
    }
}
