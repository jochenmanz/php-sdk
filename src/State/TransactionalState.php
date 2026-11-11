<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Actors\Internal\Caches\MemoryCache;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\exceptions\StateAlreadyCommitted;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

abstract class TransactionalState
{
    use StateHelpers;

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

    public function begin(int $parallelism = 10, ?array $metadata = null, string $prefix = ''): void
    {
        $this->transaction = new Transaction();
        $this->prefix = $prefix;
        $this->stateManager->loadObject($this, $prefix, $parallelism, $metadata ?? []);

        foreach ($this->reflectionClass->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $this->cache->setKey($property->getName(), $property->getValue($this));
            // @mago-expect analysis:string-member-selector — unset the reflected public property to enable magic access
            unset($this->{$property->getName()});
        }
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
        $this->throwIfCommitted();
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
        $this->transaction->upsert($key, $value);
    }

    private function throwIfCommitted(): void
    {
        if ($this->transaction->isClosed()) {
            // @infection-ignore-all — logger-only
            $this->logger->critical('Attempted to modify state after transaction is committed!');
            throw new StateAlreadyCommitted();
        }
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
        $this->throwIfCommitted();
        $this->transaction->delete($key);
        $this->cache->evict($key);
    }

    public function commit(?array $metadata = null): void
    {
        $this->throwIfCommitted();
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
        $this->transaction->close();
    }

    /** ETags are indexed by bare property name, while the store holds the prefixed key. */
    private function getEtagForKey(string $key): string
    {
        /** @var array<string, string> $etags */
        $etags = $this->stateManager->getEtagsForObject($this);

        return $etags[$key] ?? '';
    }
}
