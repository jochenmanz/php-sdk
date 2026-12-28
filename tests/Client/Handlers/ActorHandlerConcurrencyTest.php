<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PingActor extends Actor
{
    #[\Override]
    public function getType(): string
    {
        return 'Ping';
    }
}

final class StoredValueState
{
    public string $value = 'initial';
}

final class StatefulActor extends Actor
{
    #[\Override]
    public function getType(): string
    {
        return 'Stateful';
    }

    public function write(string $value): string
    {
        $previous = $this->state(StoredValueState::class)->value;
        $this->state(StoredValueState::class)->value = $value;

        return $previous;
    }
}

final class ActivatingActor extends Actor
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
        $this->handler->invoke(new ActorReference('other', 'Ping'), 'ping');
    }
}

final class ActorHandlerConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;
    private ReentrancyTokenContext $tokens;
    private ActorHandler $handler;
    private ActorRuntime $runtime;

    public function testEachTaskSendsTheReentrancyTokenItInherited(): void
    {
        $this->build(['ping' => 2]);
        $this->tokens->setToken(['request-1']);
        $other = new ActorReference('other', 'Ping');

        Concurrent::all(
            fn() => $this->handler->invoke($other, 'ping'),
            fn() => Concurrent::all(fn() => $this->handler->invoke($other, 'ping')),
        );

        self::assertCount(2, $this->sidecar->headers);
        foreach ($this->sidecar->headers as $headers) {
            self::assertSame(['request-1'], $headers['Dapr-Reentrancy-Id']);
        }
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
        $later = $this->runtime->resolveActor($reference, static fn(Actor $actor): string => $actor->getId());
        self::assertSame('a', $later);
        self::assertSame(['ping'], $this->sidecar->requested, 'Actor should reactivate on the next turn');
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
     * @param array<string, int> $latency
     * @param list<string> $failing
     * @param (Closure(string, string): ?array{0: int, 1: string})|null $answers
     */
    private function build(array $latency, array $failing = [], ?Closure $answers = null): void
    {
        $this->sidecar = new VirtualSidecar($latency, $failing, answers: $answers);
        Scheduler::get()->attach($this->sidecar);
        $this->tokens = new ReentrancyTokenContext();
        $this->handler = DaprClient::over($this->sidecar, reentrancy: $this->tokens)->actor;
        $logger = new NullLogger();
        $config = new ActorConfig([
            'Ping' => PingActor::class,
            'Activating' => ActivatingActor::class,
            'Stateful' => StatefulActor::class,
        ]);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->handler,
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $this->runtime = new ActorRuntime(
            $config,
            $factory,
            $logger,
            $this->handler,
        );
    }
}
