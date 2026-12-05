<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;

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
            } catch (LockAcquiringException|LockConflictedException $failure) {
                $conflict = $failure;
            }
        });

        self::assertInstanceOf(
            LockAcquiringException::class,
            $conflict,
            'a pending local acquisition is an in-progress error: a conflict makes Symfony retry blockingly',
        );
        self::assertNotInstanceOf(LockConflictedException::class, $conflict);
        self::assertCount(1, $this->sidecar->requested, 'one lock request, not two competing tokens');
        self::assertTrue($this->store->exists($key));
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

        self::assertSame([true, false], $acquired, 'the first acquisition could finish');
        self::assertInstanceOf(LockAcquiringException::class, $second);
        self::assertCount(1, $this->sidecar->requested);
    }

    public function testAnEquivalentStoreShareTheGuardOfAPendingAcquisition(): void
    {
        $other = new DaprLockStore(new LockHandler($this->sidecar));
        $key = new Key('resource');
        $refused = [];

        Concurrent::all(fn() => $this->store->save($key), static function () use ($other, $key, &$refused): void {
            foreach (['delete', 'save'] as $method) {
                try {
                    $other->{$method}($key);
                } catch (LockReleasingException|LockAcquiringException) {
                    $refused[] = $method;
                }
            }
        });

        self::assertSame(['delete', 'save'], $refused, 'the second store saw the acquisition the first one has pending');
        self::assertCount(1, $this->sidecar->requested, 'no second lock and no unlock was sent');
        self::assertTrue($this->store->exists($key));
    }

    public function testTheFirstOfTwoStaggeredReleasesDoesNotConfirmTheOtherOne(): void
    {
        $key = new Key('resource');
        $this->store->save($key);
        $this->sidecar = $this->sidecarWith([
            '/v1.0-alpha1/unlock/lockstore' => 3,
            '/v1.0-alpha1/lock/lockstore' => 1,
            'w2' => 2,
            'w3' => 3,
        ]);
        $state = new StateHandler($this->sidecar);
        $acquisitionBetween = null;

        Concurrent::all(fn() => $this->store->delete($key), function () use ($key, $state): void {
            $state->get('s', 'w2'); // the second release starts while the first is pending
            $this->store->delete($key);
        }, function () use ($key, $state, &$acquisitionBetween): void {
            $state->get('s', 'w3'); // the first reply has come in, the second has not
            try {
                $this->store->save($key);
                $acquisitionBetween = 'acquired';
            } catch (LockAcquiringException) {
                $acquisitionBetween = 'refused';
            }
        });

        self::assertSame('refused', $acquisitionBetween, 'a release is unconfirmed until its last reply has come in');
        self::assertFalse($this->store->exists($key));
        $this->store->save($key);
        self::assertTrue($this->store->exists($key), 'once both replies are in, the key can be acquired again');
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

    /**
     * @param array<string, int> $latency
     */
    private function sidecarWith(array $latency): VirtualSidecar
    {
        $sidecar = new VirtualSidecar($latency);
        Scheduler::get()->attach($sidecar);
        $this->store = new DaprLockStore(new LockHandler($sidecar));

        return $sidecar;
    }
}
