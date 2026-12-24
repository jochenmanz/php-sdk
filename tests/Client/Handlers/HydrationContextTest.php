<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallingAnswer
{
    public static ?DaprClient $dapr = null;

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        self::$dapr?->actor->invoke(new ActorReference('other', 'Type'), 'nested');

        return new self();
    }
}

/**
 * An answer becomes the class given as `$as` in the task that made the call. Calls that this class makes there carry the
 * reentrancy token of that task, not the one of another task.
 */
final class HydrationContextTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(DaprClient): mixed}>
     */
    public static function calls(): iterable
    {
        $as = CallingAnswer::class;
        yield 'binding' => [static fn(DaprClient $dapr) => $dapr->binding->send('queue', 'get', as: $as)->data];
        yield 'invocation' => [static fn(DaprClient $dapr) => $dapr->invoke->invoke('orders', 'get', as: $as)];
        yield 'actor method' => [static fn(DaprClient $dapr) => $dapr->actor->invoke(new ActorReference('id', 'Type'), 'm', as: $as)];
        yield 'state' => [static fn(DaprClient $dapr) => $dapr->state->get('store', 'key', $as)->value];
    }

    /**
     * @param Closure(DaprClient): mixed $call
     */
    #[DataProvider('calls')]
    public function testAnAnswerIsHydratedInTheTaskThatCalled(Closure $call): void
    {
        $sidecar = new VirtualSidecar(defaultLatency: 2);
        Scheduler::get()->attach($sidecar);
        CallingAnswer::$dapr = $dapr = DaprClient::over($sidecar);
        $dapr->reentrancy->setToken(['outside']);
        $run = static fn(string $token): Closure => static function () use ($dapr, $call, $token): mixed {
            $dapr->reentrancy->setToken([$token]);

            return $call($dapr);
        };

        try {
            $answers = Concurrent::all($run('task-1'), $run('task-2'));
        } finally {
            CallingAnswer::$dapr = null;
        }

        self::assertContainsOnlyInstancesOf(CallingAnswer::class, $answers);
        $nested = array_intersect_key($sidecar->headers, array_intersect($sidecar->requested, ['nested']));
        self::assertEqualsCanonicalizing([['task-1'], ['task-2']], array_column($nested, 'Dapr-Reentrancy-Id'));
    }
}
