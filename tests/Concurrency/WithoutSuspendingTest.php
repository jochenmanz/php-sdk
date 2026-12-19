<?php

declare(strict_types=1);

use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use PHPUnit\Framework\TestCase;

/**
 * A withoutSuspending() section, which an actor property hook runs in: SDK waits inside it block, it never lets a
 * sibling task run in its middle, and it holds only the fiber that opened it.
 */
final class WithoutSuspendingTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testASectionHoldsOnlyItsOwnFiber(): void
    {
        $scheduler = Scheduler::get();
        // A host loop's request that suspends its own fiber inside a section, as an asynchronous cache may
        $request = new Fiber(static fn() => $scheduler->withoutSuspending(static fn() => Fiber::suspend()));
        $request->start();

        $suspendable = Concurrent::all(static fn(): bool => $scheduler->suspendable() !== null);

        $request->resume();
        self::assertSame([true], $suspendable, 'another fiber still suspends on its waits');
    }

    public function testANestedGroupInsideASectionRunsNoSiblingInItsMiddle(): void
    {
        $events = [];

        Concurrent::all(static function () use (&$events): void {
            // Starts first and is due while the section below waits: it must not resume until the section has ended
            Concurrent::delay(0.001);
            $events[] = 'sibling runs';
        }, static function () use (&$events): void {
            Scheduler::get()->withoutSuspending(static function () use (&$events): void {
                $events[] = 'section starts';
                Concurrent::all(static fn() => Concurrent::delay(0.02), static fn() => Concurrent::delay(0.02));
                self::assertSame('first', Concurrent::race(static fn(): string => 'first', static fn(): string => 'second'));
                $events[] = 'section ends';
            });
        });

        self::assertSame(['section starts', 'section ends', 'sibling runs'], $events);
    }

    public function testARaceInsideASectionIsSettledByItsFirstClosure(): void
    {
        $ran = [];

        $failure = Scheduler::get()->withoutSuspending(static function () use (&$ran): ?Throwable {
            try {
                Concurrent::race(static function () use (&$ran): never {
                    $ran[] = 'first';
                    throw new RuntimeException('first fails');
                }, static function () use (&$ran): string {
                    $ran[] = 'second';

                    return 'second';
                });
            } catch (RuntimeException $failure) {
                return $failure;
            }

            return null;
        });

        self::assertSame('first fails', $failure?->getMessage());
        self::assertSame(['first'], $ran, 'a later closure never runs once the first has settled the race');
    }
}
