<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorState;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Cache\MemoryCache;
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

final class StoredValueState extends ActorState
{
    public string $value = 'initial';
}

/** An actor with state of its own. */
final class StatefulActor extends AbstractActor
{
    public function __construct(
        string $id,
        private readonly StoredValueState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Stateful';
    }

    public function write(string $value): string
    {
        $previous = $this->state->value;
        $this->state->value = $value;

        return $previous;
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

    public function testATurnCancelledDuringItsCommitLeavesStateThatALaterTurnCanReadAndCommit(): void
    {
        /** @var array<string, string> $stored the sidecar's actor state */
        $stored = [];
        $this->build(['bad' => 1, 'state' => 9], failing: ['bad'], answers: static function (
            string $path,
            string $body,
        ) use (&$stored): ?array {
            if (str_ends_with($path, '/state')) {
                foreach (json_decode($body, true, flags: JSON_THROW_ON_ERROR) as $operation) {
                    $stored[$operation['request']['key']] = $operation['request']['value'];
                }

                return [204, ''];
            }
            $key = basename($path);

            return isset($stored[$key]) ? [200, json_encode($stored[$key])] : [204, ''];
        });
        $reference = new ActorReference('s', 'Stateful');
        $write = fn(string $value): mixed => $this->runtime->resolveActor(
            $reference,
            fn(StatefulActor $actor): string => $actor->write($value),
        );
        $cancelledInTheCommit = false;

        try {
            Concurrent::all(fn() => new StateHandler($this->sidecar)->get('s', 'bad'), static function () use (
                $write,
                &$cancelledInTheCommit,
            ): mixed {
                try {
                    return $write('lost');
                } catch (TaskCancelled $cancelled) {
                    $cancelledInTheCommit = true;

                    throw $cancelled;
                }
            });
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }

        self::assertTrue($cancelledInTheCommit, 'the turn was cancelled while its commit was in flight');
        self::assertSame([], $stored, 'the cancelled commit never reached the sidecar');
        self::assertSame('initial', $write('fresh'), 'a later turn reads the state the sidecar holds');
        self::assertSame(['value' => 'fresh'], $stored, 'and its own write commits');
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     * @param (Closure(string, string): ?array{0: int, 1: string})|null $answers
     */
    private function build(array $latency, array $failing = [], ?Closure $answers = null): void
    {
        $this->sidecar = new VirtualSidecar($latency, $failing, answers: $answers);
        Scheduler::get()->attach($this->sidecar);
        $this->tokens = new ReentrancyTokenContext();
        $this->handler = new ActorHandler($this->sidecar, $this->tokens);
        $logger = new NullLogger();
        $config = new ActorConfig(['Ping' => PingActor::class, 'Activating' => ActivatingActor::class, 'Stateful' => StatefulActor::class], cacheClass: MemoryCache::class);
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
