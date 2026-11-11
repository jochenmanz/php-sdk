<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

abstract class ActorState
{
    private Transaction $transaction;
    private ReflectionClass $reflection;
    private ActorReference $reference;
    private CacheInterface $cache;

    public function __construct(
        private ActorHandler $actorHandler,
        private LoggerInterface $logger,
    ) {}

    public function init(ActorReference $reference, CacheInterface $cache): void
    {
        $this->reference = $reference;
        $this->reflection = new ReflectionClass($this);

        foreach ($this->reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            // @mago-expect analysis:string-member-selector — unset the reflected public property to enable magic access
            unset($this->{$property->name});
        }
        $this->transaction = new Transaction();
        // @infection-ignore-all — logger-only
        $this->logger->debug('Starting a new transaction for {t}||{i}', [
            't' => $reference->getActorType(),
            'i' => $reference->getActorId(),
        ]);

        $this->cache = $cache;
    }

    public function saveState(): void
    {
        // @infection-ignore-all — logger-only
        $this->logger->debug('Committing transaction for {t}||{i}', [
            't' => $this->reference->getActorType(),
            'i' => $this->reference->getActorId(),
        ]);

        $this->actorHandler->saveActorState($this->reference, $this->transaction);
        $this->cache->flushCache();

        $this->resetTransaction();
    }

    private function resetTransaction(): void
    {
        foreach ($this->reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            // @mago-expect analysis:string-member-selector — unset the reflected public property to enable magic access
            unset($this->{$property->name});
        }
        $this->transaction = new Transaction();
        // @infection-ignore-all — logger-only
        $this->logger->debug('Starting a new transaction for {t}||{i}', [
            't' => $this->reference->getActorType(),
            'i' => $this->reference->getActorId(),
        ]);
    }

    public function rollBack(): void
    {
        $this->cache->reset();
        // @infection-ignore-all — logger-only
        $this->logger->debug('Rolled back transaction');
        $this->transaction = new Transaction();
    }

    public function __get(string $key): mixed
    {
        if ($this->reflection->hasProperty($key)) {
            try {
                // @mago-expect analysis:mixed-assignment — cached actor state values are intentionally untyped payloads
                $value = $this->cache->getKey($key);
            } catch (KeyNotFound) {
                // @mago-expect analysis:mixed-assignment — loaded actor state values are intentionally untyped payloads
                $value = $this->loadKey($key);
            }

            return Hydrator::resolveFromProperty($this->reflection->getProperty($key), $value);
        }

        return null;
    }

    public function __set(string $key, mixed $value): void
    {
        if (!$this->reflection->hasProperty($key)) {
            throw new InvalidArgumentException(
                "{$key} on " . static::class . ' is not defined and thus will not be stored.',
            );
        }
        $this->cache->setKey($key, $value);
        $this->transaction->upsert($key, $value);
    }

    private function loadKey(string $key): mixed
    {
        $property = $this->reflection->getProperty($key);

        try {
            // @mago-expect analysis:mixed-assignment — actor state values are intentionally untyped payloads
            $state = $this->actorHandler->getActorState($this->reference, $key);
        } catch (KeyNotFound) {
            // @mago-expect analysis:mixed-assignment — reflected state defaults may have any declared type
            $state = $property->hasDefaultValue() ? $property->getDefaultValue() : null;
        }

        $this->cache->setKey($key, $state);

        return $state;
    }

    public function __isset(string $key): bool
    {
        try {
            return $this->cache->getKey($key) !== null;
        } catch (KeyNotFound) {
            return $this->loadKey($key) !== null;
        }
    }

    public function __unset(string $key): void
    {
        $this->transaction?->delete($key);
        $this->cache->evict($key);
    }
}
