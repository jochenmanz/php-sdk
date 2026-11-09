<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
use Dapr\Helpers\Hydrator;
use Dapr\State\Attributes\StateStore;
use Dapr\State\Internal\StateHelpers;

/**
 * Class StateManager
 * @package Dapr\State
 */
class StateManager implements IManageState
{
    use StateHelpers;

    private \WeakMap $objMap;

    public function __construct(
        private StateHandler $state,
    ) {
        $this->objMap = new \WeakMap();
    }

    #[\Override]
    public function saveState(string $storeName, StateItem $item): void
    {
        if ($item->etag === null) {
            $this->state->saveState($storeName, $item->key, $item->value, $item->consistency, $item->metadata);
            return;
        }
        $this->state->trySaveState(
            $storeName,
            $item->key,
            $item->value,
            $item->etag,
            $item->consistency,
            $item->metadata,
        );
    }

    #[\Override]
    public function getState(
        string $storeName,
        string $key,
        mixed $defaultValue = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): mixed {
        $response = $this->state->getStateAndEtag($storeName, $key, consistency: $consistency, metadata: $metadata);
        return new StateItem(
            $key,
            $response['value'] ?? $defaultValue,
            $consistency,
            $response['etag'] ?? '',
            $metadata,
        );
    }

    #[\Override]
    public function deleteKeys(string $storeName, array $keys, array $metadata = []): void
    {
        foreach ($keys as $key) {
            $this->state->tryDeleteState($storeName, $key, '', metadata: $metadata);
        }
    }

    #[\Override]
    public function saveObject(
        object $item,
        string $prefix = '',
        null|array $metadata = null,
        ?Consistency $consistency = null,
    ): void {
        $reflection = new \ReflectionClass($item);
        $store = self::getDescription($reflection);
        $consistency = $store->consistency !== '' ? Consistency::from($store->consistency) : null;
        $keys = $this->objMap[$item] ?? [];
        $items = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $key = $property->getName();
            $items[] = new StateItem(
                "{$prefix}{$key}",
                $property->getValue($item),
                $consistency,
                isset($keys[$key]) ? (string) $keys[$key] : null,
                $metadata ?? [],
            );
        }
        $this->state->saveBulkState($store->name, $items);
    }

    #[\Override]
    public function loadObject(
        object $into,
        string $prefix = '',
        int $parallelism = 10,
        array $metadata = [],
    ): void {
        $reflection = new \ReflectionClass($into);
        $store = self::getDescription($reflection);
        $properties = $reflection->getProperties(\ReflectionProperty::IS_PUBLIC);
        $etags = [];
        $results = $this->state->getBulkState(
            $store->name,
            array_map(fn(string $key): string => $prefix . $key, array_column($properties, 'name')),
            $parallelism,
            $metadata,
        );
        foreach ($results as $key => $item) {
            $etags[$key] = $item['etag'];
            $property = $prefix !== '' ? substr($key, strlen($prefix)) : $key;
            $value = Hydrator::resolveFromProperty(
                $reflection->getProperty($property),
                $item['value'],
            );
            if ($value !== null) {
                $into->$property = $value;
                $etags[$property] = $item['etag'];
            }
        }

        $this->objMap[$into] = $etags;
    }

    public function executeTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->state->executeStateTransaction($storeName, $operations, $metadata);
    }

    public function getEtagsForObject(object $obj): array
    {
        return $this->objMap[$obj] ?? [];
    }
}
