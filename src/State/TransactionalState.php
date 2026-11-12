<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Actors\Internal\Caches\MemoryCache;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\exceptions\IllegalStateTransition;
use Dapr\exceptions\StateAlreadyCommitted;
use Dapr\exceptions\TransactionNotBegun;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\Transaction;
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
    private MemoryCache $cache;
    private string $prefix = '';

    public function __construct(
        private StateManager $stateManager,
        private LoggerInterface $logger,
    ) {
        $this->reflectionClass = new \ReflectionClass($this);
        $this->cache = new MemoryCache(new ActorReference('', ''), '');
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
            TransactionPhase::Open => $this->warnWhenDiscardingOperations(),
            TransactionPhase::Committed => null,
            TransactionPhase::Loading => throw IllegalStateTransition::of($this, $this->phase, 'begin'),
        };

        $this->phase = TransactionPhase::Loading;
        $this->transaction = new Transaction();
        $this->prefix = $prefix;
        $this->cache->reset();
        DeclaredProperties::seedDefaults($this->reflectionClass, $this->cache);
        try {
            $this->stateManager->loadObject($this, $prefix, $parallelism, $metadata ?? []);
            DeclaredProperties::moveIntoCache($this, $this->reflectionClass, $this->cache);
        } catch (\Throwable $failure) {
            $this->phase = TransactionPhase::New;
            // On the first begin() the load assigns the plain properties one by one. Undo that, or the next begin()
            // takes the values it already loaded for writes made before it.
            if ($firstBegin) {
                DeclaredProperties::restoreDefaults($this, $this->reflectionClass);
            }
            throw $failure;
        }
        $this->phase = TransactionPhase::Open;
    }

    public function __get(string $key): mixed
    {
        try {
            return $this->cache->getKey($key);
        } catch (KeyNotFound) {
            return null;
        }
    }

    public function __set(string $key, mixed $value): void
    {
        $this->assertWritable('write');
        if (!$this->reflectionClass->hasProperty($key)) {
            // @infection-ignore-all — logger-only
            $this->logger->critical('{key} is not defined on transactional class and is not stored', [
                'key' => $key,
            ]);
            throw new InvalidArgumentException(
                "{$key} does not_exist on " . static::class . ' is not defined and thus will not be stored.',
            );
        }
        $this->cache->setKey($key, $value);
        // While loading, the store's values arrive through here. They are not changes to commit.
        if ($this->phase === TransactionPhase::Open) {
            $this->transaction->upsert($key, $value);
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

    private function warnWhenDiscardingOperations(): void
    {
        if (!$this->transaction->isEmpty()) {
            // @infection-ignore-all — logger-only
            $this->logger->warning('begin() discarded the pending operations of an open transaction');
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
        };
    }

    private function rejectCommitted(): never
    {
        // @infection-ignore-all — logger-only
        $this->logger->critical('Attempted to modify state after transaction is committed!');
        throw new StateAlreadyCommitted();
    }

    public function __isset(string $key): bool
    {
        try {
            return $this->cache->getKey($key) !== null;
        } catch (KeyNotFound) {
            return false;
        }
    }

    public function __unset(string $key): void
    {
        // begin() unsets every declared property, including those a reload already unset. That is not a deletion.
        if ($this->phase === TransactionPhase::Loading) {
            return;
        }

        $this->assertWritable('unset');
        $this->transaction->delete($key);
        $this->cache->evict($key);
    }

    public function commit(?array $metadata = null): void
    {
        $this->assertWritable('commit');
        $store = self::getDescription($this->reflectionClass);
        $consistency = $store->defaultConsistency();
        /** @var list<array{operation: 'upsert', request: array{key: string, value: mixed}}|array{operation: 'delete', request: array{key: string}}> $transaction */
        $transaction = $this->transaction->getTransaction();
        $operations = [];
        foreach ($transaction as $operation) {
            if ($operation['operation'] === 'upsert') {
                /** @var array{key: string, value: mixed} $request */
                $request = $operation['request'];
                $operations[] = new UpsertTransactionRequest(
                    $this->prefix . $request['key'],
                    $request['value'],
                    $this->getEtagForKey($request['key']),
                    consistency: $consistency,
                );
                continue;
            }

            $operations[] = new DeleteTransactionRequest(
                $this->prefix . $operation['request']['key'],
                $this->getEtagForKey($operation['request']['key']),
                consistency: $consistency,
            );
        }
        if ($operations !== []) {
            $this->stateManager->executeTransaction($store->name, $operations, $metadata ?? []);
        }
        $this->phase = TransactionPhase::Committed;
    }

    /** ETags are indexed by bare property name, while the store holds the prefixed key. */
    private function getEtagForKey(string $key): string
    {
        /** @var array<string, string> $etags */
        $etags = $this->stateManager->getEtagsForObject($this);

        return $etags[$key] ?? '';
    }
}
