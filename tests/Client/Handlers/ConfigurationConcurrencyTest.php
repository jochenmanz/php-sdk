<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\StateHandler;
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

final class ConfigurationConcurrencyTest extends TestCase
{
    public function testACancellationAfterTheRegistrationAnswerStillUnsubscribesIt(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            // the failing sibling comes first, so its failure is delivered before the registration's answer is read
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertNull(
            $thrown->orphanedSubscription,
            'Cleanup succeeded; no orphaned subscription should remain',
        );
        self::assertSame(['bad', 'subscribe', 'unsubscribe'], $sidecar->requested);
        self::assertStringContainsString('/sub-1/unsubscribe', $this->lastPath($sidecar));
    }

    public function testAFailedCleanupAfterACancellationKeepsTheSubscriptionIdForRecovery(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1], ['bad', 'unsubscribe']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertEquals(new ConfigurationSubscription('config', 'sub-1'), $thrown->orphanedSubscription);
        self::assertInstanceOf(DaprException::class, $thrown->getPrevious());
    }

    public function testAnUnconfirmedCleanupAfterACancellationKeepsTheSubscriptionIdForRecovery(): void
    {
        $sidecar = new VirtualSidecar(
            ['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1],
            ['bad'],
            answers: static fn(string $path): ?array => str_ends_with($path, '/unsubscribe') ? [200, '{"ok":false}'] : null,
        );
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertEquals(new ConfigurationSubscription('config', 'sub-1'), $thrown->orphanedSubscription);
        self::assertInstanceOf(DaprException::class, $thrown->getPrevious());
    }

    public function testACancellationWhileTheRegistrationIsPendingSendsNoUnsubscribe(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 9, 'bad' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static fn() => $handler->register(
                'config',
                ['key'],
            ));
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertSame(
            ['bad', 'subscribe'],
            $sidecar->requested,
            'Unsubscribe must not be sent when registration outcome is unknown',
        );
    }

    private function lastPath(VirtualSidecar $sidecar): string
    {
        return $sidecar->paths[array_key_last($sidecar->paths)] ?? '';
    }
}
