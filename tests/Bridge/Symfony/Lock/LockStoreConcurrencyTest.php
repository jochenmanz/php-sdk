<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Lock;

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;

final class LockStoreConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;
    private DaprLockStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new VirtualSidecar(defaultLatency: 3);
        Scheduler::get()->attach($this->sidecar);
        $this->store = new DaprLockStore(new LockHandler($this->sidecar));
    }

    public function testAReleaseDuringAnAcquisitionIsRefusedNotSilentlyIgnored(): void
    {
        $key = new Key('resource');
        $refused = null;

        Concurrent::all(fn() => $this->store->save($key), function () use ($key, &$refused): void {
            try {
                $this->store->delete($key);
            } catch (LockReleasingException $failure) {
                $refused = $failure;
            }
        });

        self::assertInstanceOf(LockReleasingException::class, $refused, 'Release must not report false success');
        self::assertTrue($this->store->exists($key), 'Acquisition should complete and hold the lock');
        $this->store->delete($key);
        self::assertFalse($this->store->exists($key), 'Release after acquisition should succeed');
    }

    public function testABlockingAcquireOfAKeyThatIsBeingAcquiredFailsInsteadOfStallingTheScheduler(): void
    {
        $lock = new LockFactory($this->store)->createLock('resource');
        $second = null;

        $acquired = Concurrent::all(static fn(): bool => $lock->acquire(true), static function () use (
            $lock,
            &$second,
        ): bool {
            try {
                return $lock->acquire(true);
            } catch (LockAcquiringException $failure) {
                $second = $failure;

                return false;
            }
        });

        self::assertSame([true, false], $acquired, 'First acquisition should succeed');
        self::assertInstanceOf(LockAcquiringException::class, $second);
        self::assertCount(1, $this->sidecar->requested);
    }

    public function testALockWhoseAcquisitionWasCancelledIsReleasedWithItsToken(): void
    {
        $key = new Key('resource');
        try {
            Concurrent::all(fn() => $this->store->save($key), static function (): never {
                Concurrent::delay(0);
                throw new RuntimeException('sibling');
            });
        } catch (RuntimeException) {
            self::assertFalse($this->store->exists($key));
        }

        $this->store->delete($key);

        // The sidecar may have granted the lock before the call was aborted
        self::assertCount(2, $this->sidecar->bodies);
        [$lock, $unlock] = array_map(static fn(string $body): array => json_decode($body, true), $this->sidecar->bodies);
        self::assertSame($lock['lockOwner'], $unlock['lockOwner']);
    }

    public function testAnAcquisitionDuringAReleaseIsRefusedWhileTheReleaseIsUnconfirmed(): void
    {
        $key = new Key('resource');
        $this->store->save($key);
        $this->sidecar->requested = [];
        $refused = null;

        Concurrent::all(fn() => $this->store->delete($key), function () use ($key, &$refused): void {
            try {
                $this->store->save($key);
            } catch (LockAcquiringException $failure) {
                $refused = $failure;
            }
        });

        self::assertInstanceOf(LockAcquiringException::class, $refused);
        self::assertCount(1, $this->sidecar->requested, 'Only the unlock request should be sent');
        self::assertFalse($this->store->exists($key));
    }
}
