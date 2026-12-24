<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\DeclaredStore;
use Dapr\State\Internal\Transaction;
use Dapr\State\Internal\TransactionOperations;
use Dapr\State\Internal\TransactionPhase;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

// @mago-expect lint:too-many-methods — magic accessors, lifecycle guards, and commit share one phase state machine
abstract class TransactionalState
{
    private TransactionPhase $phase = TransactionPhase::New;
    private Transaction $transaction;
    private \ReflectionClass $reflectionClass;
    /** @var array<string, mixed> */
    private array $values = [];
    private string $prefix = '';

    public function __construct(
        private StateManager $stateManager,
        private LoggerInterface $logger,
    ) {
        $this->reflectionClass = new \ReflectionClass($this);
    }

    /**
     * Loads keys from the state store and opens a new transaction.
     *
     * Calling it again while open or committed reloads all keys and discards any pending operations.
     *
     * @throws IllegalStateTransition if a property was assigned before the first `begin()` (such writes bypass change
     *                             tracking and would never be persisted)
     *
     * @param array<string, string|int|float|bool>|null $metadata
     */
    public function begin(int $parallelism = 10, ?array $metadata = null, string $prefix = ''): void
    {
        $defaults = DeclaredProperties::defaults($this->reflectionClass);
        match ($this->phase) {
            TransactionPhase::New => $this->assertNothingWrittenYet(),
            TransactionPhase::Open, TransactionPhase::Committed => null,
            TransactionPhase::Loading,
            TransactionPhase::Hydrating,
            TransactionPhase::Committing,
                => throw IllegalStateTransition::of($this, $this->phase, 'begin'),
        };

        $previousPhase = $this->phase;
        // Readers see these until the new values are there.
        $previousValues = $previousPhase === TransactionPhase::New ? $defaults : $this->values;
        // Enable magic accessors before suspending so concurrent writes are rejected instead of overwritten on load.
        $this->phase = TransactionPhase::Hydrating;
        DeclaredProperties::take($this, $this->reflectionClass);
        $this->values = $previousValues;
        $this->phase = TransactionPhase::Loading;
        try {
            $objects = $this->stateManager->objects();
            $loaded = $objects->read($this, $prefix, $parallelism, $metadata ?? []);
            $this->phase = TransactionPhase::Hydrating;
            $this->values = $defaults;
            $objects->apply($this, $loaded);
        } catch (\Throwable $failure) {
            $this->phase = $previousPhase;
            $this->values = $previousValues;
            throw $failure;
        }
        $this->transaction = new Transaction();
        $this->prefix = $prefix;
        $this->phase = TransactionPhase::Open;
    }

    /**
     * Rejects `StateManager::loadObject()` and `saveObject()` while a transaction is open (from `begin()` until
     * `commit()` finishes): direct loads would stage loaded values as writes, and direct saves would bypass the
     * transaction and spend its ETags.
     *
     * @internal called by {@see StateManager}
     *
     * @throws IllegalStateTransition
     */
    public static function assertOutsideTransaction(object $object, string $trigger): void
    {
        if (
            $object instanceof self
            && in_array(
                $object->phase,
                [
                    TransactionPhase::Open,
                    TransactionPhase::Loading,
                    TransactionPhase::Hydrating,
                    TransactionPhase::Committing,
                ],
                true,
            )
        ) {
            throw IllegalStateTransition::of($object, $object->phase, $trigger);
        }
    }

    public function __get(string $key): mixed
    {
        // A property whose delete is staged reads as it will after the next begin().
        return array_key_exists($key, $this->values)
            ? $this->values[$key]
            : DeclaredProperties::defaults($this->reflectionClass)[$key] ?? null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->assertWritable('write');
        $this->assertDeclaredStateProperty($key);
        $this->values[$key] = $value;
        // During hydration, assignments come from the loaded snapshot and are not dirty writes.
        if ($this->phase === TransactionPhase::Open) {
            $this->transaction->upsert($key, $value);
        }
    }

    private function assertDeclaredStateProperty(string $key): void
    {
        if (!DeclaredProperties::includes($this->reflectionClass, $key)) {
            $this->logger->critical('{key} is not defined on transactional class and is not stored', [
                'key' => $key,
            ]);
            throw new InvalidArgumentException(
                "{$key} is not a property of " . static::class . ', so it would not be stored.',
            );
        }
    }

    private function assertNothingWrittenYet(): void
    {
        $written = DeclaredProperties::written($this, $this->reflectionClass);
        if ($written !== []) {
            throw new IllegalStateTransition(
                static::class . ' was written before begin(), which would never be persisted: '
                    . implode(', ', $written),
            );
        }
    }

    /**
     * @throws IllegalStateTransition before `begin()`, after `commit()` and while either of them runs
     */
    private function assertWritable(string $trigger): void
    {
        match ($this->phase) {
            TransactionPhase::Open, TransactionPhase::Hydrating => null,
            TransactionPhase::Loading => throw IllegalStateTransition::of($this, $this->phase, $trigger),
            TransactionPhase::New => throw new IllegalStateTransition(
                "Cannot {$trigger} on " . static::class . ' before begin()',
            ),
            TransactionPhase::Committed => $this->rejectCommitted($trigger),
            TransactionPhase::Committing => throw IllegalStateTransition::of($this, $this->phase, $trigger),
        };
    }

    private function rejectCommitted(string $trigger): never
    {
        $this->logger->critical('Attempted to modify state after transaction is committed!');
        throw IllegalStateTransition::of($this, $this->phase, $trigger);
    }

    public function __isset(string $key): bool
    {
        return ($this->values[$key] ?? null) !== null;
    }

    public function __unset(string $key): void
    {
        // begin() unsets every declared property (including already-unset ones during reload); ignore those calls.
        if ($this->phase === TransactionPhase::Hydrating) {
            return;
        }

        $this->assertWritable('unset');
        $this->assertDeclaredStateProperty($key);
        $this->transaction->delete($key);
        unset($this->values[$key]);
    }

    /**
     * @param array<string, string|int|float|bool>|null $metadata
     */
    public function commit(?array $metadata = null): void
    {
        $this->assertWritable('commit');
        // Snapshot serialization may invoke user code (e.g., jsonSerialize()) that suspends; lock out writes until
        // commit settles so changes cannot be silently omitted. A failed commit reverts to Open for retry.
        $this->phase = TransactionPhase::Committing;
        try {
            $store = DeclaredStore::of($this->reflectionClass);
            $objects = $this->stateManager->objects();
            $operations = TransactionOperations::from(
                $this->transaction,
                $this->prefix,
                $objects->etagsOf($this),
                $store->consistency,
            );
            if ($operations !== []) {
                $objects->transact($this, $store->name, $operations, $metadata ?? []);
            }
        } catch (\Throwable $failure) {
            $this->phase = TransactionPhase::Open;
            throw $failure;
        }
        $this->phase = TransactionPhase::Committed;
    }
}
