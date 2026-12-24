<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\State\Internal\EncodedJson;
use Dapr\State\Internal\Transaction;
use Throwable;

/**
 * A property of a state object, and the JSON it had when it was loaded or last saved. If it has another JSON now, it has
 * changed. JSON is null for a property without a value.
 *
 * @internal
 */
final class TrackedProperty
{
    /** What the property has in a new object. */
    private readonly ?PropertySnapshot $default;

    private ?PropertySnapshot $saved = null;

    /** What the last save sends or has sent. */
    private ?PropertySnapshot $sent = null;

    /** Whether a save was sent without a confirmation, so that the store may have the old or the new value. */
    public private(set) bool $isUncertain = false;

    public function __construct(
        private readonly StateProperty $property,
    ) {
        $this->default = $property->snapshot();
    }

    /** The object has the values of the store. */
    public function loaded(): void
    {
        // Not the JSON from the store, which may write the same number or date in another way.
        $this->saved = $this->property->snapshot();
    }

    /** Adds the change to `$transaction`, if there is one. Later writes do not affect it. */
    public function stage(Transaction $transaction): void
    {
        $this->sent = $this->property->snapshot();
        if (!$this->isSent()) {
            return;
        }
        if ($this->sent === null) {
            $transaction->delete($this->property->name);

            return;
        }
        $transaction->upsert($this->property->name, new EncodedJson($this->sent->json()));
    }

    /** From now on, the store may have what {@see stage()} has added. */
    public function sending(): void
    {
        $this->isUncertain = $this->isSent();
    }

    /** The store has what {@see stage()} has added. After `unset()`, the property has its default again. */
    public function saved(): void
    {
        $this->saved = $this->sent ?? $this->default;
        $this->isUncertain = false;
        if ($this->sent === null && !$this->property->hasValue()) {
            $this->rollBack();
        }
    }

    public function isSaved(): bool
    {
        try {
            return PropertySnapshot::areEqual($this->property->snapshot(), $this->saved);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return false; // What has no JSON does not come from the store.
        }
    }

    /** Gives the property the value that was saved last. */
    public function rollBack(): void
    {
        if ($this->saved !== null) {
            $this->property->assign(JsonHelper::decode($this->saved->json()));

            return;
        }
        $this->property->unset();
    }

    /**
     * After a rollback, takes over what the store really has.
     *
     * @param array<string, mixed> $values of the keys that exist
     */
    public function refresh(array $values): void
    {
        if (!$this->isSaved()) {
            return; // Another task has changed it in the meantime. The next save sends it in any case.
        }
        if (array_key_exists($this->property->name, $values)) {
            $this->property->assign($values[$this->property->name]);
            $this->saved = $this->property->snapshot();
        } else {
            $this->reset();
        }
        $this->isUncertain = false;
    }

    private function reset(): void
    {
        $this->saved = $this->default;
        $this->rollBack();
    }

    private function isSent(): bool
    {
        return !PropertySnapshot::areEqual($this->sent, $this->saved) || $this->isUncertain;
    }
}
