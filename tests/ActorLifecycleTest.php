<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorState;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\Cache\FileCache;
use Dapr\Client\Handlers\ActorHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;

require_once __DIR__ . '/DaprTests.php';

final class LifecycleState extends ActorState
{
    public ?string $value = null;
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface LifecycleActorApi
{
    public function put(string $value): void;

    public function fail(): void;
}

final class LifecycleActor extends AbstractActor implements LifecycleActorApi
{
    public static bool $writeOnDeactivation = false;
    public static bool $throwOnDeactivation = false;
    public static int $activations = 0;

    public function __construct(
        string $id,
        private LifecycleState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Lifecycle';
    }

    #[\Override]
    public function onActivation(): void
    {
        ++self::$activations;
    }

    #[\Override]
    public function onDeactivation(): void
    {
        if (self::$throwOnDeactivation) {
            throw new RuntimeException('onDeactivation failed');
        }
        if (self::$writeOnDeactivation) {
            $this->state->value = 'goodbye';
        }
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
    }

    public function fail(): void
    {
        throw new RuntimeException('the call failed');
    }
}

/**
 * The activation lifecycle of an actor in the runtime, against the real file cache.
 */
class ActorLifecycleTest extends DaprTests
{
    /** @var list<string> */
    private array $cacheDirectories = [];

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        LifecycleActor::$writeOnDeactivation = false;
        LifecycleActor::$throwOnDeactivation = false;
        LifecycleActor::$activations = 0;
    }

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->cacheDirectories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
        parent::tearDown();
    }

    public function testDeactivationLeavesNoCacheFileBehind(): void
    {
        [$runtime, $reference] = $this->runtimeWith([new Response(204)]);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));
        self::assertNotSame([], $this->cacheFiles($reference), 'the first turn flushed its state to the cache');

        // The deactivate callback runs as a turn, like ActorCallbacks::deactivate().
        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));

        self::assertSame([], $this->cacheFiles($reference));
    }

    public function testWritesInOnDeactivationAreCommittedBeforeTheCacheIsCleared(): void
    {
        LifecycleActor::$writeOnDeactivation = true;
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $reference] = $this->runtimeWith(stack: $stack);

        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));

        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"goodbye"}}]',
            $this->getLastRequest($stack),
        );
        self::assertSame([], $this->cacheFiles($reference));
    }

    public function testDeactivateOutsideATurnClearsImmediatelyAndTheNextTurnActivatesAgain(): void
    {
        [$runtime, $reference] = $this->runtimeWith([new Response(204)]);
        $actor = $runtime->resolveActor($reference, fn($actor) => $actor);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));

        $runtime->deactivateActor($actor);

        self::assertSame([], $this->cacheFiles($reference));
        $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame(2, LifecycleActor::$activations);
    }

    public function testFailedDeactivationTurnStillClearsTheCache(): void
    {
        [$runtime, $reference] = $this->runtimeWith([new Response(204)]);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));

        $thrown = null;
        try {
            $runtime->resolveActor($reference, static function ($actor) use ($runtime): void {
                $runtime->deactivateActor($actor);

                throw new RuntimeException('turn failed after deactivation');
            });
        } catch (RuntimeException $caught) {
            $thrown = $caught;
        }

        self::assertNotNull($thrown, 'The turn failure must propagate');
        self::assertSame([], $this->cacheFiles($reference));
    }

    public function testOuterTurnThatSurvivesAFailedNestedTurnCommitsWhatItWritesAfterwards(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $reference] = $this->runtimeWith(stack: $stack);

        $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference): void {
            $runtime->doMethod($outer, 'put', 'before');
            try {
                $runtime->resolveActor($reference, fn($inner) => $runtime->doMethod($inner, 'fail', null));
            } catch (RuntimeException) {
            }
            $runtime->doMethod($outer, 'put', 'after');
        });

        // The failed nested turn rolled back the whole activation, "before" included. What the outer turn writes
        // after that is its own to keep, and it must reach the sidecar instead of being dropped with the turn.
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"after"}}]',
            $this->getLastRequest($stack),
        );
    }

    public function testFailedNestedTurnKeepsTheActivationUntilTheEnclosingTurnEnds(): void
    {
        [$runtime, $reference] = $this->runtimeWith();
        $activationsInsideTheTurn = null;

        $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference, &$activationsInsideTheTurn): void {
            try {
                $runtime->resolveActor($reference, fn($inner) => $runtime->doMethod($inner, 'fail', null));
            } catch (RuntimeException) {
            }
            // Another nested call must reach the instance the enclosing turn uses, not a second one with the same cache.
            $runtime->resolveActor($reference, fn($again) => self::assertSame($outer, $again));
            $activationsInsideTheTurn = LifecycleActor::$activations;
        });

        self::assertSame(1, $activationsInsideTheTurn);
        $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame(2, LifecycleActor::$activations, 'the failed activation was dropped once its turn ended');
    }

    public function testLateFailureOfAnEnclosingTurnAfterAFailedNestedTurnDropsTheActivationOnce(): void
    {
        [$runtime, $reference] = $this->runtimeWith();

        $thrown = null;
        try {
            $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference): void {
                try {
                    $runtime->resolveActor($reference, fn($inner) => $runtime->doMethod($inner, 'fail', null));
                } catch (RuntimeException) {
                }

                throw new RuntimeException('the enclosing turn failed too');
            });
        } catch (RuntimeException $caught) {
            $thrown = $caught;
        }
        self::assertSame('the enclosing turn failed too', $thrown?->getMessage());

        $runtime->resolveActor($reference, fn($actor) => $actor);
        $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame(2, LifecycleActor::$activations, 'one fresh activation, then it stays active');
    }

    public function testDeactivationRequestedBeforeAFailedNestedTurnStillHappensAtTheEndOfTheEnclosingTurn(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $reference] = $this->runtimeWith(stack: $stack);

        $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference): void {
            $runtime->deactivateActor($outer);
            try {
                $runtime->resolveActor($reference, fn($inner) => $runtime->doMethod($inner, 'fail', null));
            } catch (RuntimeException) {
            }
            $runtime->doMethod($outer, 'put', 'written after the failure');
        });

        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"written after the failure"}}]',
            $this->getLastRequest($stack),
        );
        self::assertSame([], $this->cacheFiles($reference), 'the requested deactivation cleared the cache after the commit');
    }

    public function testThrowingOnDeactivationInsideATurnStillClearsTheCache(): void
    {
        [$runtime, $reference] = $this->runtimeWith([new Response(204)]);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));
        LifecycleActor::$throwOnDeactivation = true;

        $thrown = null;
        try {
            $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));
        } catch (RuntimeException $caught) {
            $thrown = $caught;
        }

        self::assertSame('onDeactivation failed', $thrown?->getMessage(), 'The hook failure must propagate');
        self::assertSame([], $this->cacheFiles($reference));
    }

    public function testThrowingOnDeactivationOutsideATurnStillDropsTheActorAndClearsTheCache(): void
    {
        [$runtime, $reference] = $this->runtimeWith([new Response(204)]);
        $actor = $runtime->resolveActor($reference, fn($actor) => $actor);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));
        LifecycleActor::$throwOnDeactivation = true;

        $thrown = null;
        try {
            $runtime->deactivateActor($actor);
        } catch (RuntimeException $caught) {
            $thrown = $caught;
        }

        self::assertSame('onDeactivation failed', $thrown?->getMessage(), 'The hook failure must propagate');
        self::assertSame([], $this->cacheFiles($reference));
        LifecycleActor::$throwOnDeactivation = false;
        $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame(2, LifecycleActor::$activations, 'the next turn activates a fresh instance');
    }

    public function testNestedTurnCommitsOnceAtTheOutermostTurn(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $reference] = $this->runtimeWith(stack: $stack);

        $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference): void {
            $runtime->doMethod($outer, 'put', 'outer');
            $runtime->resolveActor($reference, fn($inner) => $runtime->doMethod($inner, 'put', 'inner'));
        });

        self::assertSame(1, LifecycleActor::$activations);
        self::assertCount(1, $stack->history, 'the inner turn did not commit');
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"inner"}}]',
            $stack->history[0]['request'],
        );
    }

    public function testRejectedCommitDiscardsTheActivationAndClearsTheCacheOfARequestedDeactivation(): void
    {
        // The first turn flushes a cache file; the sidecar rejects the commit of the second.
        [$runtime, $reference] = $this->runtimeWith([new Response(204), new Response(500)]);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));
        self::assertNotSame([], $this->cacheFiles($reference));

        $thrown = null;
        try {
            $runtime->resolveActor($reference, static function ($actor) use ($runtime): void {
                $runtime->doMethod($actor, 'put', 'rejected');
                $runtime->deactivateActor($actor);
            });
        } catch (\Throwable $caught) {
            $thrown = $caught;
        }

        self::assertNotNull($thrown, 'The rejected commit must fail the turn');
        self::assertSame([], $this->cacheFiles($reference));
        $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertSame(2, LifecycleActor::$activations, 'the failed activation was dropped');
    }

    public function testDeactivationThatArrivesInsideANestedTurnWaitsForTheOutermostTurn(): void
    {
        // One commit for the first turn, one for the outer turn's write after the inner turn ended.
        [$runtime, $reference] = $this->runtimeWith([new Response(204), new Response(204)]);
        $runtime->resolveActor($reference, fn($actor) => $runtime->doMethod($actor, 'put', 'kept'));

        $runtime->resolveActor($reference, static function ($outer) use ($runtime, $reference): void {
            $runtime->resolveActor($reference, fn($inner) => $runtime->deactivateActor($inner));
            // The inner turn ended, but the outer one still uses the activation.
            $runtime->doMethod($outer, 'put', 'after inner');
        });

        self::assertSame([], $this->cacheFiles($reference));
    }

    /**
     * @param list<Response> $responses
     * @return array{ActorRuntime, ActorReference}
     */
    public function testACancelledActorTypeLookupIsNotReportedAsNotFound(): void
    {
        $logger = new NullLogger();
        $config = new class(['Lifecycle' => LifecycleActor::class], cacheClass: FileCache::class) extends ActorConfig {
            #[\Override]
            public function getActorClass(string $daprType): ?string
            {
                // A host's own lookup that waits on a call, cancelled by its group
                throw new \Dapr\Exceptions\TaskCancelled();
            }
        };
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($this->getHttpClientStack([])->client),
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $runtime = new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);

        $this->expectException(\Dapr\Exceptions\TaskCancelled::class);
        $runtime->resolveActor(new ActorReference('cancelled-lookup', 'Lifecycle'), static fn($actor) => $actor);
    }

    private function runtimeWith(array $responses = [], ?\Dapr\Mocks\MockedHttpClientContainer $stack = null): array
    {
        $stack ??= $this->getHttpClientStack($responses);
        $logger = new NullLogger();
        $config = new ActorConfig(['Lifecycle' => LifecycleActor::class], cacheClass: FileCache::class);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $runtime = new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);
        $reference = new ActorReference('life-' . bin2hex(random_bytes(4)), 'Lifecycle');
        $this->cacheDirectories[] = $this->cacheDirectory($reference);

        return [$runtime, $reference];
    }

    private function cacheDirectory(ActorReference $reference): string
    {
        return (
            sys_get_temp_dir()
            . '/actor-cache/'
            . hash('sha256', $reference->getActorType())
            . '/'
            . hash('sha256', $reference->getActorId())
        );
    }

    /** @return list<string> */
    private function cacheFiles(ActorReference $reference): array
    {
        return glob($this->cacheDirectory($reference) . '/*.actor') ?: [];
    }
}
