<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PingActor extends AbstractActor
{
    public static int $activations = 0;

    #[\Override]
    public function getType(): string
    {
        return 'Ping';
    }

    #[\Override]
    public function onActivation(): void
    {
        ++self::$activations;
    }
}

/** An actor whose activation calls another actor through the client. */
final class ActivatingActor extends AbstractActor
{
    public function __construct(
        string $id,
        private readonly ActorHandler $handler,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Activating';
    }

    #[\Override]
    public function onActivation(): void
    {
        $this->handler->invokeActorMethod('POST', new ActorReference('other', 'Ping'), 'ping');
    }
}

/**
 * Actor turns whose bodies call other actors through the client: the calls suspend their task, carry the
 * reentrancy token, and a cancelled turn leaves its actor usable.
 */
final class ActorHandlerConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;
    private ReentrancyTokenContext $tokens;
    private ActorHandler $handler;
    private ActorRuntime $runtime;

    #[\Override]
    protected function setUp(): void
    {
        PingActor::$activations = 0;
    }

    public function testTurnsOnDifferentActorsWaitForTheirCallsTogether(): void
    {
        $this->build(['ping' => 3]);
        $other = new ActorReference('other', 'Ping');

        Concurrent::all(
            fn() => $this->runtime->resolveActor(
                new ActorReference('a', 'Ping'),
                fn() => $this->handler->invokeActorMethod('POST', $other, 'ping'),
            ),
            fn() => $this->runtime->resolveActor(
                new ActorReference('b', 'Ping'),
                fn() => $this->handler->invokeActorMethod('POST', $other, 'ping'),
            ),
        );

        self::assertSame(3, $this->sidecar->now, 'two turns of three ticks finish after three, not six');
        self::assertSame(2, PingActor::$activations);
    }

    public function testEachTaskSendsTheReentrancyTokenItInherited(): void
    {
        $this->build(['ping' => 2]);
        $this->tokens->setToken(['request-1']);
        $other = new ActorReference('other', 'Ping');

        Concurrent::all(
            fn() => $this->handler->invokeActorMethod('POST', $other, 'ping'),
            fn() => Concurrent::all(fn() => $this->handler->invokeActorMethod('POST', $other, 'ping')),
        );

        self::assertCount(2, $this->sidecar->headers);
        foreach ($this->sidecar->headers as $headers) {
            self::assertSame(['request-1'], $headers['Dapr-Reentrancy-Id']);
        }
    }

    public function testACancelledTurnLeavesTheActorUsable(): void
    {
        $this->build(['bad' => 1, 'ping' => 9], failing: ['bad']);
        $reference = new ActorReference('a', 'Ping');
        $other = new ActorReference('other', 'Ping');
        $cancelledInTheTurn = false;

        try {
            Concurrent::all(fn() => new StateHandler($this->sidecar)->get('s', 'bad'), function () use (
                $reference,
                $other,
                &$cancelledInTheTurn,
            ): mixed {
                return $this->runtime->resolveActor($reference, function () use ($other, &$cancelledInTheTurn): mixed {
                    try {
                        return $this->handler->invokeActorMethod('POST', $other, 'ping');
                    } catch (TaskCancelled $cancelled) {
                        $cancelledInTheTurn = true;

                        throw $cancelled;
                    }
                });
            });
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }
        self::assertTrue($cancelledInTheTurn);

        $answer = $this->runtime->resolveActor($reference, static fn(PingActor $actor): string => $actor->getId());

        self::assertSame('a', $answer, 'a later turn runs on the same actor');
    }

    public function testCancellationDuringActivationIsNotReportedAsNotFound(): void
    {
        $this->build(['bad' => 1, 'ping' => 9], failing: ['bad']);
        $reference = new ActorReference('a', 'Activating');
        $thrown = null;

        try {
            Concurrent::all(fn() => new StateHandler($this->sidecar)->get('s', 'bad'), function () use (
                $reference,
                &$thrown,
            ): mixed {
                try {
                    return $this->runtime->resolveActor($reference, static fn(): string => 'ran');
                } catch (\Throwable $failure) {
                    $thrown = $failure;

                    throw $failure;
                }
            });
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown, 'the cancellation reaches the turn unchanged');
        $this->sidecar->requested = [];
        $later = $this->runtime->resolveActor($reference, static fn(AbstractActor $actor): string => $actor->getId());
        self::assertSame('a', $later, 'the key activates again afterwards');
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     */
    private function build(array $latency, array $failing = []): void
    {
        $this->sidecar = new VirtualSidecar($latency, $failing);
        Scheduler::get()->attach($this->sidecar);
        $this->tokens = new ReentrancyTokenContext();
        $this->handler = new ActorHandler($this->sidecar, $this->tokens);
        $logger = new NullLogger();
        $config = new ActorConfig(['Ping' => PingActor::class, 'Activating' => ActivatingActor::class], cacheClass: FileCache::class);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->handler,
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $this->runtime = new ActorRuntime(
            $config,
            new ActorStateManager($config, $factory, $logger),
            $factory,
            $logger,
        );
    }
}
