<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
use Dapr\Deserialization\IDeserializer;
use Dapr\State\Internal\StateHelpers;

/**
 * Class StateManager
 * @package Dapr\State
 */
class StateManager implements IManageState
{
    use StateHelpers;

    private static \WeakMap $objMap;

    public function __construct(
        private StateHandler $state,
        private IDeserializer $deserializer,
    ) {
        self::$objMap ??= new \WeakMap();
    }

    #[\Override]
    public function saveState(string $storeName, StateItem $item): void
    {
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
        null|Consistency $consistency = null,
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
        null|Consistency $consistency = null,
    ): void {
        $reflection = new \ReflectionClass($item);
        $store = self::getDescription($reflection);
        $keys = self::$objMap[$item] ?? [];
        $items = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $key = $property->getName();
            $items[] = new StateItem(
                "{$prefix}{$key}",
                $property->getValue($item),
                new $store->consistency(),
                $keys[$key] !== null ? (string) $keys[$key] : null,
                $metadata ?? [],
            );
        }
        $this->state->saveBulkState($store->name, $items);
    }

    #[\Override]
    public function loadObject(
        object|string $into,
        string $prefix = '',
        int $parallelism = 10,
        array $metadata = [],
    ): void {
        $reflection = new \ReflectionClass($into);
        if (is_string($into)) {
            $into = $reflection->newInstanceWithoutConstructor();
        }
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
            $property = str_replace($prefix, '', $key);
            $value = $this->deserializer->detectFromProperty(
                $reflection->getProperty($property),
                $item['value'],
            );
            if (isset($value) && $value !== null) {
                $into->$property = $value;
                $etags[$property] = $item['etag'];
            }
        }

        self::$objMap[$into] = $etags;
    }

    public function getEtagsForObject(object $obj): array
    {
        return self::$objMap[$obj] ?? [];
    }
}
