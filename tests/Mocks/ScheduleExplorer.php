<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Fiber;
use LogicException;
use WeakReference;

/**
 * Runs calls that wait for something in every possible order. Code under test marks a wait with {@see self::pause()}.
 */
final class ScheduleExplorer
{
    /** Lets the other calls go on. Does nothing outside of an explored call or a task. */
    public static function pause(): void
    {
        if (Scheduler::get()->suspendable() !== null) {
            Concurrent::delay(0.01);

            return;
        }
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
    }

    /**
     * @param Closure(): array<string, Closure(): mixed> $start sets up everything anew and returns the calls by name
     * @param Closure(array<string, mixed>, string): void $check gets what the finished calls returned, and the order
     * @param bool $abandons whether to also destroy one waiting call, at each of its waits
     *
     * @return int number of orders
     */
    public static function explore(Closure $start, Closure $check, bool $abandons = false): int
    {
        $orders = 0;
        /** @var list<int> $path index of the option that was taken at each step */
        $path = [];
        do {
            [$results, $order, $options] = self::run($start(), $path, $abandons);
            $check($results, $order);
            $orders++;
            // Go on with the next option of the last step that has one.
            while ($path !== [] && ($path[array_key_last($path)] + 1) >= $options[array_key_last($path)]) {
                array_pop($path);
            }
            if ($path !== []) {
                $path[array_key_last($path)]++;
            }
        } while ($path !== []);

        return $orders;
    }

    /**
     * @param array<string, Closure(): mixed> $calls
     * @param list<int> $path extended by the first option of every further step
     *
     * @return array{array<string, mixed>, string, list<int>} the results, the order, and the number of options per step
     */
    private static function run(array $calls, array &$path, bool $abandons): array
    {
        $fibers = array_map(static fn(Closure $call): Fiber => new Fiber($call), $calls);
        $results = $order = $counts = [];
        for ($step = 0; $fibers !== []; $step++) {
            $options = array_map(static fn(string $name): array => [$name, false], array_keys($fibers));
            if ($abandons) {
                $waiting = array_keys(array_filter($fibers, static fn(Fiber $fiber): bool => $fiber->isStarted()));
                $options = [...$options, ...array_map(static fn(string $name): array => [$name, true], $waiting)];
            }
            $counts[] = count($options);
            [$name, $isAbandoned] = $options[$path[$step] ??= 0];
            $order[] = $isAbandoned ? "{$name} abandoned" : $name;
            if ($isAbandoned) {
                $abandons = false;
                $fiber = WeakReference::create($fibers[$name]);
                unset($fibers[$name]);
                gc_collect_cycles();
                if ($fiber->get() !== null) {
                    throw new LogicException("Something still refers to the fiber of {$name}");
                }
                continue;
            }
            $fibers[$name]->isStarted() ? $fibers[$name]->resume() : $fibers[$name]->start();
            if ($fibers[$name]->isTerminated()) {
                $results[$name] = $fibers[$name]->getReturn();
                unset($fibers[$name]);
            }
        }

        return [$results, implode(', ', $order), $counts];
    }
}
