<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Fiber;
use WeakMap;

/**
 * The actor reference that applies to code running now, in the current Fiber or outside any.
 *
 * Calls on one Fiber nest strictly, so each Fiber keeps a stack and the innermost entry applies. Fibers do not see
 * each other's entries: a turn that waits on a Fiber resumes with its own reference, whatever began meanwhile. A
 * Fiber's entries go when its calls return or throw, or with the Fiber itself.
 *
 * @internal
 */
final class ReferenceScope
{
    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, list<ActorReference>> */
    private WeakMap $fibers;

    /** @var list<ActorReference> */
    private array $outsideFibers = [];

    public function __construct()
    {
        $this->fibers = new WeakMap();
    }

    /** The innermost reference of the code running now, or null outside every {@see run()}. */
    public function current(): ?ActorReference
    {
        $references = $this->references();

        return $references === [] ? null : $references[array_key_last($references)];
    }

    /**
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public function run(ActorReference $reference, callable $run): mixed
    {
        $this->store([...$this->references(), $reference]);
        try {
            return $run();
        } finally {
            // A call returns on the Fiber it began on, so its entry is still the innermost one here.
            $references = $this->references();
            array_pop($references);
            $this->store($references);
        }
    }

    /** @return list<ActorReference> */
    private function references(): array
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->outsideFibers : $this->fibers[$fiber] ?? [];
    }

    /** @param list<ActorReference> $references */
    private function store(array $references): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->outsideFibers = $references;

            return;
        }

        if ($references === []) {
            unset($this->fibers[$fiber]);

            return;
        }

        $this->fibers[$fiber] = $references;
    }
}
