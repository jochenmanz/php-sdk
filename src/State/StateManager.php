<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\exceptions\DeleteStateFailure;
use Dapr\exceptions\SaveStateFailure;
use Dapr\exceptions\StaleObjectEtags;
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\ObjectEtags;
use Dapr\State\Internal\StateHelpers;

// @mago-expect lint:cyclomatic-complexity — every persistence failure path is reported as an exception here
/**
 * Class StateManager
 * @package Dapr\State
 */
class StateManager implements IManageState
{
    use StateHelpers;

    /** @var \WeakMap<object, ObjectEtags> */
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
        $saved = $this->state->trySaveState(
            $storeName,
            $item->key,
            $item->value,
            $item->etag,
            $item->consistency,
            $item->metadata,
        );
        if (!$saved) {
            throw new SaveStateFailure("Failed to save state '{$item->key}' in store '{$storeName}'");
        }
    }

    #[\Override]
    public function getState(
        string $storeName,
        string $key,
        mixed $defaultValue = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): StateItem {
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
            if (!$this->state->tryDeleteState($storeName, $key, '', metadata: $metadata)) {
                throw new DeleteStateFailure("Failed to delete state '{$key}' in store '{$storeName}'");
            }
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
        $consistency ??= $store->defaultConsistency();
        $loaded = $this->objMap[$item] ?? null;
        if ($loaded?->spent === true && $consistency?->isFirstWrite() === true) {
            throw new StaleObjectEtags($item::class);
        }
        $keys = $loaded->etags ?? [];
        $items = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $key = $property->getName();
            $items[] = new StateItem(
                "{$prefix}{$key}",
                $property->getValue($item),
                $consistency,
                ($keys[$key] ?? null) !== null ? (string) $keys[$key] : null,
                $metadata ?? [],
            );
        }
        if (!$this->state->saveBulkState($store->name, $items)) {
            throw new SaveStateFailure("Failed to save object state to store '{$store->name}'");
        }
        if ($loaded !== null) {
            $this->objMap[$item] = $loaded->spend();
        }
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
            $property = substr($key, strlen($prefix));
            // @mago-expect analysis:mixed-assignment — Hydrator returns the property's runtime value type
            $value = Hydrator::resolveFromProperty($reflection->getProperty($property), $item['value']);
            // @mago-expect analysis:string-member-selector — Hydration targets reflected public properties
            // @mago-expect analysis:ambiguous-object-property-access — The target class is supplied at runtime
            $into->$property = $value;
            $etags[$property] = $item['etag'];
        }

        $this->objMap[$into] = new ObjectEtags($etags);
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
        $loaded = $this->objMap[$obj] ?? null;

        return $loaded === null ? [] : $loaded->etags;
    }
}
