<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\StateHelpers;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;

/**
 * Class StateManager
 * @package Dapr\State
 */
class StateManager implements IManageState
{
    use StateHelpers;

    /** @var \WeakMap<object, array<string, int|string|null>> */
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
        /** @var array{value?: mixed, etag?: string|null} $response */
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
        ?array $metadata = null,
        ?Consistency $consistency = null,
    ): void {
        $reflection = new \ReflectionClass($item);
        $store = self::getDescription($reflection);
        $consistency = $store->consistency !== '' ? Consistency::from($store->consistency) : null;
        /** @var array<string, int|string|null> $keys */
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
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        $reflection = new \ReflectionClass($into);
        $store = self::getDescription($reflection);
        $properties = $reflection->getProperties(\ReflectionProperty::IS_PUBLIC);
        $etags = [];
        /** @var array<string, array{value: mixed, etag: int|string|null, found?: bool}> $results */
        $results = $this->state->getBulkState(
            $store->name,
            array_map(static fn(string $key): string => $prefix . $key, array_column($properties, 'name')),
            $parallelism,
            $metadata,
        );
        foreach ($results as $key => $item) {
            if (!($item['found'] ?? true)) {
                continue;
            }
            $property = $prefix !== '' ? substr($key, strlen($prefix)) : $key;
            // @mago-expect analysis:mixed-assignment — Hydrator returns the property's runtime value type
            $value = Hydrator::resolveFromProperty($reflection->getProperty($property), $item['value']);
            // @mago-expect analysis:string-member-selector — Hydration targets reflected public properties
            // @mago-expect analysis:ambiguous-object-property-access — The target class is supplied at runtime
            $into->$property = $value;
            $etags[$property] = $item['etag'];
        }

        $this->objMap[$into] = $etags;
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function executeTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->state->executeStateTransaction($storeName, $operations, $metadata);
    }

    /** @return array<string, int|string|null> */
    public function getEtagsForObject(object $obj): array
    {
        return $this->objMap[$obj] ?? [];
    }
}
