<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;

/**
 * A state object whose changes are found by comparing its properties with what was saved last.
 *
 * @internal
 */
// @mago-expect lint:kan-defect — one loop over the properties per step of a save
final class TrackedState
{
    /** @var array<string, TrackedProperty> by name */
    private readonly array $properties;

    /**
     * @param Closure(list<string>): array<string, mixed> $load reads keys, and returns the decoded JSON of those that exist
     *
     * @throws InvalidArgumentException when the object cannot hold state, or a stored value does not fit its property
     */
    public function __construct(
        public readonly object $object,
        private readonly Closure $load,
    ) {
        $properties = StateProperties::of($object);
        $this->properties = array_map(
            static fn(StateProperty $property): TrackedProperty => new TrackedProperty($property),
            $properties,
        );
        // @mago-expect analysis:mixed-assignment — stored values have any type
        foreach ($load(array_keys($properties)) as $name => $value) {
            $properties[$name]->assign($value);
        }
        foreach ($this->properties as $property) {
            $property->loaded();
        }
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->properties);
    }

    /** The changes. Writes that follow do not affect the result. */
    public function stage(): Transaction
    {
        $transaction = new Transaction();
        foreach ($this->properties as $property) {
            $property->stage($transaction);
        }

        return $transaction;
    }

    /** From now on, the store may have what {@see stage()} returned. */
    public function sending(): void
    {
        foreach ($this->properties as $property) {
            $property->sending();
        }
    }

    /** The store has what {@see stage()} returned. */
    public function saved(): void
    {
        foreach ($this->properties as $property) {
            $property->saved();
        }
    }

    /** @return list<string> names of the properties that differ from what was saved last */
    public function unsaved(): array
    {
        return array_keys(array_filter(
            $this->properties,
            static fn(TrackedProperty $property): bool => !$property->isSaved(),
        ));
    }

    /** Gives every changed property the value that was saved last, in the same object. */
    public function rollBack(): void
    {
        foreach ($this->unsaved() as $name) {
            $this->properties[$name]->rollBack();
        }
    }

    /** After a rollback, reads the keys whose save was not confirmed. */
    public function refresh(): void
    {
        $uncertain = array_filter(
            $this->properties,
            static fn(TrackedProperty $property): bool => $property->isUncertain,
        );
        if ($uncertain === []) {
            return;
        }
        $values = ($this->load)(array_keys($uncertain));
        foreach ($uncertain as $property) {
            $property->refresh($values);
        }
    }
}
