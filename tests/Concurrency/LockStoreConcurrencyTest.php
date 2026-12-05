<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;

/**
 * Two tasks working on one lock key while the sidecar's answer is pending. The lock and unlock calls suspend, so the
 * store's check-then-act sequences interleave.
 */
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

        self::assertInstanceOf(LockReleasingException::class, $refused, 'the release did not pretend to succeed');
        self::assertTrue($this->store->exists($key), 'the acquisition completed and the lock is held');
        $this->store->delete($key);
        self::assertFalse($this->store->exists($key), 'a release after the acquisition works');
    }

    public function testASecondAcquisitionOfTheSameKeyWhileOneIsPendingIsRefusedAndSendsNoSecondLock(): void
    {
        $key = new Key('resource');
        $conflict = null;

        Concurrent::all(fn() => $this->store->save($key), function () use ($key, &$conflict): void {
            try {
                $this->store->save($key);
            } catch (LockConflictedException $failure) {
                $conflict = $failure;
            }
        });

        self::assertInstanceOf(LockConflictedException::class, $conflict);
        self::assertCount(1, $this->sidecar->requested, 'one lock request, not two competing tokens');
        self::assertTrue($this->store->exists($key));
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
        self::assertCount(1, $this->sidecar->requested, 'only the unlock was sent');
        self::assertFalse($this->store->exists($key));
    }
}
