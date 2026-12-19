<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\StateAlreadyCommitted;
use Dapr\Exceptions\TransactionNotBegun;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\TransactionOperations;
use Dapr\State\Internal\TransactionPhase;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

// @mago-expect lint:too-many-methods — the magic accessors, the lifecycle guards and commit share one phase
abstract class TransactionalState
{
    use StateHelpers;

    private TransactionPhase $phase = TransactionPhase::New;
    private Transaction $transaction;
    private \ReflectionClass $reflectionClass;
    /** @var array<string, mixed> The values of the declared properties, which the magic accessors read and write */
    private array $values = [];
    private string $prefix = '';

    public function __construct(
        private StateManager $stateManager,
        private LoggerInterface $logger,
    ) {
        $this->reflectionClass = new \ReflectionClass($this);
    }

    /**
     * Loads the keys and opens a new transaction.
     *
     * Calling it again, whether the state is open or committed, reloads every key and starts over: operations that
     * were still pending are discarded.
     *
     * @throws TransactionNotBegun When a property was assigned before the first `begin()`. Such a write is plain
     *                             memory and would never be persisted.
     */
    public function begin(int $parallelism = 10, ?array $metadata = null, string $prefix = ''): void
    {
        $firstBegin = $this->phase === TransactionPhase::New;
        match ($this->phase) {
            TransactionPhase::New => $this->assertNothingWrittenYet(),
            TransactionPhase::Open, TransactionPhase::Committed => null,
            TransactionPhase::Loading,
            TransactionPhase::Hydrating,
            TransactionPhase::Committing,
                => throw IllegalStateTransition::of($this, $this->phase, 'begin'),
        };

        $previousPhase = $this->phase;
        $previousValues = $this->values;
        // Route the properties through the accessors before waiting: a task that assigns one while the store is read
        // is refused, instead of writing plain memory that the load replaces.
        $this->phase = TransactionPhase::Hydrating;
        DeclaredProperties::take($this, $this->reflectionClass);
        $this->values = DeclaredProperties::defaults($this->reflectionClass);
        $this->phase = TransactionPhase::Loading;
        try {
            $loaded = $this->stateManager->readObject($this, $prefix, $parallelism, $metadata ?? []);
            $loaded->assertAssignableTo($this->reflectionClass);
            $this->phase = TransactionPhase::Hydrating;
            $this->stateManager->applyObject($this, $loaded);
        } catch (\Throwable $failure) {
            $this->phase = $previousPhase;
            $this->values = $firstBegin ? DeclaredProperties::defaults($this->reflectionClass) : $previousValues;
            throw $failure;
        }
        $this->transaction = new Transaction();
        $this->prefix = $prefix;
        $this->phase = TransactionPhase::Open;
    }

    /**
     * Refuses StateManager::loadObject() and saveObject() while a transaction is open (from begin() until commit()
     * ends): the properties then go through the transaction, so a direct load would stage the loaded values as
     * writes, and a direct save would bypass the transaction and spend its ETags.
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
        return $this->values[$key] ?? null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->assertWritable('write');
        $this->assertDeclaredStateProperty($key);
        $this->values[$key] = $value;
        // While hydrating, the store's values arrive through here. They are not changes to commit.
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
            throw new TransactionNotBegun(
                static::class . ' was written before begin(), which would never be persisted: '
                    . implode(', ', $written),
            );
        }
    }

    /**
     * @throws StateAlreadyCommitted After commit()
     * @throws TransactionNotBegun Before begin()
     */
    private function assertWritable(string $trigger): void
    {
        match ($this->phase) {
            TransactionPhase::Open, TransactionPhase::Hydrating => null,
            TransactionPhase::Loading => throw IllegalStateTransition::of($this, $this->phase, $trigger),
            TransactionPhase::New => throw new TransactionNotBegun(static::class . " cannot {$trigger} before begin()"),
            TransactionPhase::Committed => $this->rejectCommitted(),
            TransactionPhase::Committing => throw IllegalStateTransition::of($this, $this->phase, $trigger),
        };
    }

    private function rejectCommitted(): never
    {
        $this->logger->critical('Attempted to modify state after transaction is committed!');
        throw new StateAlreadyCommitted();
    }

    public function __isset(string $key): bool
    {
        return ($this->values[$key] ?? null) !== null;
    }

    public function __unset(string $key): void
    {
        // begin() unsets every declared property, including those a reload already unset. That is not a deletion.
        if ($this->phase === TransactionPhase::Hydrating) {
            return;
        }

        $this->assertWritable('unset');
        $this->assertDeclaredStateProperty($key);
        $this->transaction->delete($key);
        unset($this->values[$key]);
    }

    public function commit(?array $metadata = null): void
    {
        $this->assertWritable('commit');
        // From here the snapshot is on its way, and building it may run caller code that suspends (a value's
        // jsonSerialize()): a write now would succeed here and be missing from it, so it is refused until the outcome
        // is known. A failed commit leaves the transaction open for another attempt.
        $this->phase = TransactionPhase::Committing;
        try {
            $store = self::getDescription($this->reflectionClass);
            $operations = TransactionOperations::from(
                $this->transaction,
                $this->prefix,
                $this->stateManager->getEtagsForObject($this),
                $store->defaultConsistency(),
            );
            if ($operations !== []) {
                $this->stateManager->executeObjectTransaction($this, $store->name, $operations, $metadata ?? []);
            }
        } catch (\Throwable $failure) {
            $this->phase = TransactionPhase::Open;
            throw $failure;
        }
        $this->phase = TransactionPhase::Committed;
    }
}
