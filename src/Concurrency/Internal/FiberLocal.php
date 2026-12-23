<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Fiber;
use WeakMap;

/**
 * A value that each fiber has for itself. Tasks inherit the values of the fiber that started their group.
 *
 * Instances are tracked weakly so collected services drop out.
 *
 * @template T
 *
 * @internal
 */
final class FiberLocal
{
    /** @var WeakMap<self<mixed>, true>|null */
    private static ?WeakMap $instances = null;

    /** @var WeakMap<Fiber, T> */
    private WeakMap $byFiber;

    /** @var T outside any fiber */
    private mixed $main;

    /**
     * @param T $default
     * @param ?\Closure(): T $inherited what the tasks of the current fiber start with; its value when omitted
     */
    public function __construct(
        private readonly mixed $default,
        private readonly ?\Closure $inherited = null,
    ) {
        $this->main = $default;
        $this->byFiber = new WeakMap();
        self::$instances ??= new WeakMap();
        self::$instances[$this] = true;
    }

    /**
     * @return T
     */
    public function get(): mixed
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->main : $this->byFiber[$fiber] ?? $this->default;
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->main = $value;

            return;
        }
        $this->byFiber[$fiber] = $value;
    }

    /**
     * @return list<array{self<mixed>, mixed}> what tasks of the current fiber start with, for {@see restoreAll()}
     */
    public static function captureAll(): array
    {
        $values = [];
        foreach (self::$instances ?? [] as $local => $_) {
            $values[] = [$local, $local->inherited === null ? $local->get() : ($local->inherited)()];
        }

        return $values;
    }

    /**
     * @return list<array{self<mixed>, mixed}> every value of the current fiber, for {@see restoreAll()}
     */
    public static function saveAll(): array
    {
        $values = [];
        foreach (self::$instances ?? [] as $local => $_) {
            $values[] = [$local, $local->get()];
        }

        return $values;
    }

    /**
     * @param list<array{self<mixed>, mixed}> $values
     */
    public static function restoreAll(array $values): void
    {
        // @mago-expect analysis:mixed-assignment — each value has the type of its own instance
        foreach ($values as [$local, $value]) {
            $local->set($value);
        }
    }
}
