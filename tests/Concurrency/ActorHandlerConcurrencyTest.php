<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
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

        self::assertSame(3, $this->sidecar->now, 'Two 3-tick turns should finish in 3 ticks, not 6');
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
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }
        self::assertTrue($cancelledInTheTurn);

        $answer = $this->runtime->resolveActor($reference, static fn(PingActor $actor): string => $actor->getId());

        self::assertSame('a', $answer, 'Subsequent turn should run on the same actor');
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
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown, 'Cancellation must propagate to the turn unchanged');
        $this->sidecar->requested = [];
        $later = $this->runtime->resolveActor($reference, static fn(AbstractActor $actor): string => $actor->getId());
        self::assertSame('a', $later, 'Actor should reactivate on the next turn');
    }

    public function testATurnCancelledDuringItsCommitLeavesStateThatALaterTurnCanReadAndCommit(): void
    {
        /** @var array<string, string> $stored */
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
        $write =
            fn(string $value): mixed => $this->runtime->resolveActor($reference, fn(StatefulActor $actor): string => $actor->write(
                $value,
            ));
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
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertTrue($cancelledInTheCommit, 'Turn should be cancelled while its commit is in flight');
        self::assertSame([], $stored, 'Cancelled commit must not reach the sidecar');
        self::assertSame('initial', $write('fresh'), 'Subsequent turn should read state from the sidecar');
        self::assertSame(['value' => 'fresh'], $stored, 'Subsequent turn write should commit');
    }

    /**
     * @return iterable<string, array{0: Closure(ActorHandler, ActorReference): void}>
     */
    public static function reminderAndTimerCalls(): iterable
    {
        yield 'create reminder' => [
            static fn(ActorHandler $handler, ActorReference $actor) => $handler->createActorReminder(
                $actor,
                new Reminder('r', new DateInterval('PT1S'), []),
            ),
        ];
        yield 'delete reminder' => [
            static fn(ActorHandler $handler, ActorReference $actor) => $handler->deleteActorReminder($actor, 'r'),
        ];
        yield 'create timer' => [
            static fn(ActorHandler $handler, ActorReference $actor) => $handler->createActorTimer(
                $actor,
                new Timer('t', new DateInterval('PT1S'), new DateInterval('PT1S'), 'tick'),
            ),
        ];
        yield 'delete timer' => [
            static fn(ActorHandler $handler, ActorReference $actor) => $handler->deleteActorTimer($actor, 't'),
        ];
    }

    /**
     * @param Closure(ActorHandler, ActorReference): void $call
     */
    #[DataProvider('reminderAndTimerCalls')]
    public function testReminderAndTimerCallsSuspendTheirTaskAndConfirmWith204(Closure $call): void
    {
        $this->build(['r' => 3, 't' => 3], answers: static fn(): array => [204, '']);
        $actor = new ActorReference('a', 'Ping');

        Concurrent::all(fn() => $call($this->handler, $actor), fn() => $call($this->handler, $actor));

        self::assertSame(3, $this->sidecar->now, 'Two 3-tick calls should finish in 3 ticks, not 6');
        self::assertSame(0, $this->sidecar->blockingWaits, 'Tasks should suspend rather than block');
    }

    /**
     * @param Closure(ActorHandler, ActorReference): void $call
     */
    #[DataProvider('reminderAndTimerCalls')]
    public function testReminderAndTimerCallsThrowUnlessTheSidecarAnswers204(Closure $call): void
    {
        $this->build([], answers: static fn(): array => [200, '{"ok":true}']);

        try {
            Concurrent::all(fn() => $call($this->handler, new ActorReference('a', 'Ping')));
            self::fail('HTTP 200 must not confirm the change');
        } catch (DaprException $exception) {
            self::assertSame(200, $exception->getCode());
        }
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
        $config = new ActorConfig([
            'Ping' => PingActor::class,
            'Activating' => ActivatingActor::class,
            'Stateful' => StatefulActor::class,
        ], cacheClass: MemoryCache::class);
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
