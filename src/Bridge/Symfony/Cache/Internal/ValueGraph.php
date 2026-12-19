<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache\Internal;

/**
 * Depth-first walk over arrays and object properties that stops at the first node a predicate accepts. The walk is
 * bounded without calling serialization hooks or property accessors: each object is visited once, so cyclic graphs
 * end, and a graph that is too deep or too large counts as accepted.
 *
 * @internal
 */
final class ValueGraph
{
    private const int MAX_NODES = 10_000;
    private const int MAX_DEPTH = 128;

    private \SplObjectStorage $seen;

    private int $work = 0;

    /** @param \Closure(mixed): bool $isBad */
    private function __construct(
        private readonly \Closure $isBad,
    ) {
        $this->seen = new \SplObjectStorage();
    }

    /**
     * Whether `$isBad` accepts any node of `$value`'s graph, or the graph is too deep or too large to walk.
     *
     * @param \Closure(mixed): bool $isBad
     */
    public static function any(mixed $value, \Closure $isBad): bool
    {
        return new self($isBad)->visit($value, 0);
    }

    private function visit(mixed $value, int $depth): bool
    {
        if (++$this->work > self::MAX_NODES) {
            return true;
        }
        if (is_object($value)) {
            if ($this->seen->offsetExists($value)) {
                return false;
            }
            $this->seen->offsetSet($value);
        }
        if ($depth > self::MAX_DEPTH || ($this->isBad)($value)) {
            return true;
        }
        if (is_array($value) || is_object($value)) {
            // @mago-expect analysis:invalid-type-cast — Inspect private properties without invoking user methods.
            // @mago-expect analysis:mixed-assignment — Cache values can contain arbitrary nested values.
            foreach ((array) $value as $child) {
                if ($this->visit($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }
}
