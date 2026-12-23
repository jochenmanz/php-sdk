<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TurnState extends ActorState
{
    public int $writes = 0;
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface TurnActorApi
{
    public function write(): int;
}

final class TurnActor extends AbstractActor implements TurnActorApi
{
    public static int $activations = 0;

    public function __construct(
        string $id,
        private TurnState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Turn';
    }

    #[\Override]
    public function onActivation(): void
    {
        ++self::$activations;
    }

    public function write(): int
    {
        return ++$this->state->writes;
    }
}

final class ActorTurnsTest extends TestCase
{
    private ?VirtualSidecar $sidecar = null;
    private ?string $cacheDirectory = null;

    #[\Override]
    protected function setUp(): void
    {
        TurnActor::$activations = 0;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob(($this->cacheDirectory ?? '/nonexistent') . '/*') ?: [] as $file) {
            unlink($file);
        }
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testTwoTasksOnOneActorRunAsSharedTurns(): void
    {
        [$runtime, $reference, $state] = $this->runtime(['a' => 3, 'b' => 3]);

        $turns = Concurrent::all(
            static fn(): array => $runtime->resolveActor($reference, static fn(TurnActor $actor): array => [
                $state->get('s', 'a')->key,
                $runtime->doMethod($actor, 'write', null),
            ]),
            static fn(): array => $runtime->resolveActor($reference, static fn(TurnActor $actor): array => [
                $state->get('s', 'b')->key,
                $runtime->doMethod($actor, 'write', null),
            ]),
        );

        self::assertSame('a', $turns[0][0]);
        self::assertSame('b', $turns[1][0]);
        self::assertSame(3, $this->sidecar?->now, 'Both turns should suspend concurrently');
        self::assertSame(1, TurnActor::$activations, 'Both turns should share one activation');
    }

    public function testCancelledTurnRollsBackItsChangesAndLeavesTheActorUsable(): void
    {
        [$runtime, $reference, $state] = $this->runtime(['bad' => 1, 'slow' => 9], failing: ['bad']);
        $cancelledInsideTheTurn = false;

        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use (
                $runtime,
                $reference,
                $state,
                &$cancelledInsideTheTurn,
            ): mixed {
                return $runtime->resolveActor($reference, static function (TurnActor $actor) use (
                    $runtime,
                    $state,
                    &$cancelledInsideTheTurn,
                ): mixed {
                    $runtime->doMethod($actor, 'write', null);
                    try {
                        return $state->get('s', 'slow');
                    } catch (TaskCancelled $cancelled) {
                        $cancelledInsideTheTurn = true;

                        throw $cancelled;
                    }
                });
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }
        self::assertTrue($cancelledInsideTheTurn, 'Turn should be cancelled while suspended');

        $result = $runtime->resolveActor($reference, static fn(TurnActor $actor): int => $runtime->doMethod(
            $actor,
            'write',
            null,
        ));

        self::assertSame(1, $result, 'Cancelled turn write must be rolled back');
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     *
     * @return array{ActorRuntime, ActorReference, StateHandler}
     */
    private function runtime(array $latency, array $failing = []): array
    {
        $this->sidecar = new VirtualSidecar($latency, $failing);
        Scheduler::get()->attach($this->sidecar);

        $http = new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 8, new Response(204))))]);
        $logger = new NullLogger();
        $config = new ActorConfig(['Turn' => TurnActor::class], cacheClass: FileCache::class);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => new ActorHandler(new GuzzleTransport($http), new ReentrancyTokenContext()),
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $runtime = new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);
        $reference = new ActorReference('turn-' . bin2hex(random_bytes(4)), 'Turn');
        $this->cacheDirectory =
            sys_get_temp_dir()
            . '/actor-cache/'
            . hash('sha256', $reference->getActorType())
            . '/'
            . hash('sha256', $reference->getActorId());

        return [$runtime, $reference, new StateHandler($this->sidecar)];
    }
}
