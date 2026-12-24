<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A sibling fails while a task subscribes. The sidecar must not keep a subscription that nobody knows.
 */
final class ConfigurationConcurrencyTest extends TestCase
{
    /** @return iterable<string, array{int, list<string>, ?array{int, string}, list<string>, bool}> */
    public static function cancellations(): iterable
    {
        yield 'before the answer' => [9, [], null, ['bad', 'subscribe'], false];
        yield 'after the answer' => [2, [], null, ['bad', 'subscribe', 'unsubscribe'], false];
        yield 'after the answer, unsubscribe fails' => [2, ['unsubscribe'], null, ['bad', 'subscribe', 'unsubscribe'], true];
        yield 'after the answer, unsubscribe is not confirmed' => [2, [], [200, '{"ok":false}'], ['bad', 'subscribe', 'unsubscribe'], true];
    }

    /**
     * @param int $latency of the subscription; the failure of the sibling arrives after 2 ticks
     * @param list<string> $failing
     * @param ?array{int, string} $unsubscribed
     * @param list<string> $requested
     */
    #[DataProvider('cancellations')]
    public function testACancelledSubscriptionIsEndedOrReported(int $latency, array $failing, ?array $unsubscribed, array $requested, bool $isOrphaned): void
    {
        $sidecar = new VirtualSidecar(
            ['subscribe' => $latency, 'bad' => 2],
            ['bad', ...$failing],
            answers: static fn(string $path): ?array => str_ends_with($path, '/sub-1/unsubscribe') ? $unsubscribed : null,
        );
        Scheduler::get()->attach($sidecar);
        $dapr = DaprClient::over($sidecar);
        $thrown = null;

        try {
            // the failing sibling comes first, so its failure is delivered before the answer of the subscription is read
            Concurrent::all(static fn() => $dapr->state->get('s', 'bad'), static function () use ($dapr, &$thrown): void {
                try {
                    $dapr->configuration->subscribe('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    throw $thrown = $cancelled;
                }
            });
            self::fail('Expected the failure of the sibling');
        } catch (DaprException) {
        }

        self::assertSame($requested, $sidecar->requested);
        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertEquals($isOrphaned ? new ConfigurationSubscription('config', 'sub-1') : null, $thrown->orphanedSubscription);
        self::assertSame($isOrphaned, $thrown->getPrevious() instanceof DaprException);
    }
}
