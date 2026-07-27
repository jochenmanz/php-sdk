<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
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
            $value = self::resolvePropertyValue(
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

    /**
     * Resolve a property value from raw data using type information.
     */
    private static function resolvePropertyValue(\ReflectionProperty $property, mixed $data): mixed
    {
        $type = $property->getType();

        if ($type === null || !($type instanceof \ReflectionNamedType) || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) || !is_array($data)) {
            return $data;
        }

        if (method_exists($className, 'fromArray')) {
            return $className::fromArray($data);
        }

        $obj = (new \ReflectionClass($className))->newInstanceWithoutConstructor();

        foreach ($data as $propName => $propValue) {
            if (property_exists($obj, $propName)) {
                $obj->$propName = $propValue;
            }
        }

        return $obj;
    }
}
