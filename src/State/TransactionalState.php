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
            TransactionPhase::Loading, TransactionPhase::Committing => throw IllegalStateTransition::of(
                $this,
                $this->phase,
                'begin',
            ),
        };

        $previousPhase = $this->phase;
        $previousValues = $this->values;
        $this->phase = TransactionPhase::Loading;
        $this->values = DeclaredProperties::defaults($this->reflectionClass);
        try {
            $this->stateManager->loadObject($this, $prefix, $parallelism, $metadata ?? []);
            $this->values = array_replace($this->values, DeclaredProperties::take($this, $this->reflectionClass));
        } catch (\Throwable $failure) {
            $this->phase = $previousPhase;
            $this->values = $previousValues;
            // On the first begin() the load assigns the plain properties one by one. Undo that, or the next begin()
            // takes the values it already loaded for writes made before it.
            if ($firstBegin) {
                DeclaredProperties::restoreDefaults($this, $this->reflectionClass);
            }
            throw $failure;
        }
        $this->transaction = new Transaction();
        $this->prefix = $prefix;
        $this->phase = TransactionPhase::Open;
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
        // While loading, the store's values arrive through here. They are not changes to commit.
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
            TransactionPhase::Open, TransactionPhase::Loading => null,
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
        if ($this->phase === TransactionPhase::Loading) {
            return;
        }

        $this->assertWritable('unset');
        $this->assertDeclaredStateProperty($key);
        $this->transaction->delete($key);
        unset($this->values[$key]);
    }

    public function commit(?array $metadata = null): void
    {
        if ($this->phase === TransactionPhase::Loading) {
            throw IllegalStateTransition::of($this, $this->phase, 'commit');
        }
        $this->assertWritable('commit');
        $store = self::getDescription($this->reflectionClass);
        $operations = TransactionOperations::from(
            $this->transaction,
            $this->prefix,
            $this->stateManager->getEtagsForObject($this),
            $store->defaultConsistency(),
        );
        if ($operations !== []) {
            // The snapshot is on its way: a write now would succeed here and be missing from it, so it is refused
            // until the outcome is known. A failed commit leaves the transaction open for another attempt.
            $this->phase = TransactionPhase::Committing;
            try {
                $this->stateManager->executeTransaction($store->name, $operations, $metadata ?? []);
            } catch (\Throwable $failure) {
                $this->phase = TransactionPhase::Open;
                throw $failure;
            }
        }
        $this->phase = TransactionPhase::Committed;
    }
}
