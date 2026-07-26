<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Actors\Internal\Caches\MemoryCache;
use Dapr\Client\DaprClient;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Deserialization\IDeserializer;
use Dapr\exceptions\StateAlreadyCommitted;
use Dapr\Serialization\ISerializer;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Class TransactionalState
 * @package Dapr\State
 */
abstract class TransactionalState
{
    use StateHelpers;

    private DaprClient $client;
    private Transaction $transaction;
    private IManageState $stateManager;
    private \ReflectionClass $reflectionClass;
    private MemoryCache $cache;

    public function __construct(
        ContainerInterface|DaprClient $container,
        private LoggerInterface $logger,
        private ISerializer $serializer,
        private IDeserializer $deserializer,
    ) {
        if ($container instanceof ContainerInterface) {
            $this->client = $container->get(DaprClient::class);
        } else {
            $this->client = $container;
        }

        $this->stateManager = new StateManager($this->client, $this->deserializer);
        $this->reflectionClass = new \ReflectionClass($this);
        $this->cache = new MemoryCache(new ActorReference('', ''), '');
    }

    /**
     * Begin a transaction
     *
     * @param int $parallelism The parallelism for the initial loading of state
     * @param array|null $metadata Metadata for initial loading
     * @param string $prefix The key prefix
     */
    public function begin(int $parallelism = 10, null|array $metadata = null, string $prefix = ''): void
    {
        $this->transaction = new Transaction($this->serializer, $this->deserializer);
        $this->stateManager->loadObject($this, $prefix, $parallelism, $metadata ?? []);

        foreach ($this->reflectionClass->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $value = $property->getValue($this);
            unset($this->{$property->getName()});
            $this->cache->setKey($property->getName(), $value);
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
        if ($this->transaction->is_closed) {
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

    public function commit(array|null $metadata = null): void
    {
        $this->throwIfCommitted();
        $store = self::getDescription($this->reflectionClass);
        $operations = array_map(fn(array $operation): mixed => match ($operation['operation']) {
            'upsert' => new UpsertTransactionRequest(
                $operation['request']['key'],
                $operation['request']['value'],
                $this->getEtagForKey($operation['request']['key']),
                consistency: new $store->consistency(),
            ),
            'delete' => new DeleteTransactionRequest(
                $operation['request']['key'],
                $this->getEtagForKey($operation['request']['key']),
                consistency: new $store->consistency(),
            ),
        }, $this->transaction->getTransaction());
        if ($operations !== []) {
            $this->client->executeStateTransaction($store->name, $operations, $metadata ?? []);
        }
        $this->transaction->is_closed = true;
    }

    private function getEtagForKey(string $key): null|string
    {
        return self::$objMap[$this][$key] ?? '';
    }
}
