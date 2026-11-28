<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DeleteStateFailure;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Exceptions\StaleObjectEtags;
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\ObjectEtags;
use Dapr\State\Internal\StateHelpers;

// @mago-expect lint:cyclomatic-complexity — every persistence failure path is reported as an exception here
/**
 * Class StateManager
 * @package Dapr\State
 */
class StateManager
{
    use StateHelpers;

    /** @var \WeakMap<object, ObjectEtags> */
    private \WeakMap $objMap;

    public function __construct(
        private StateHandler $state,
    ) {
        $this->objMap = new \WeakMap();
    }

    /**
     * Save state to a state store
     *
     * @param string $storeName The store name
     * @param StateItem $item
     */
    public function save(string $storeName, StateItem $item): void
    {
        if ($item->etag === null) {
            $this->state->saveBulk($storeName, [$item]);
            return;
        }
        try {
            $saved = $this->state->trySave(
                $storeName,
                $item->key,
                $item->value,
                $item->etag,
                $item->consistency,
                $item->metadata,
            );
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save state '{$item->key}' in store '{$storeName}'", previous: $e);
        }
        if (!$saved) {
            throw new SaveStateFailure(
                "State '{$item->key}' in store '{$storeName}' changed since it was read (ETag mismatch)",
            );
        }
    }

    /**
     * Retrieve a StateItem wrapper from the store, including value and etag.
     * The native mixed return type is retained for external implementor compatibility.
     *
     * @param string $storeName The store name
     * @param string $key The key
     * @param mixed $defaultValue The default value if not set
     * @param array<array-key, mixed> $metadata Metadata to pass on to the store
     * @param Consistency|null $consistency Whether to use strong or eventual consistency
     *
     * @return StateItem The wrapper; read its value property for the stored value.
     */
    public function get(
        string $storeName,
        string $key,
        mixed $defaultValue = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): StateItem {
        $item = $this->state->getWithEtag($storeName, $key, consistency: $consistency, metadata: $metadata);
        return new StateItem($key, $item->value ?? $defaultValue, $consistency, $item->etag ?? '', $metadata);
    }

    /**
     * Delete state keys
     *
     * @param string $storeName The store name
     * @param list<string> $keys The keys to delete
     * @param array<array-key, mixed> $metadata Metadata to pass on to the store
     */
    public function deleteKeys(string $storeName, array $keys, array $metadata = []): void
    {
        foreach ($keys as $key) {
            try {
                $this->state->delete($storeName, $key, metadata: $metadata);
            } catch (DaprException $e) {
                throw new DeleteStateFailure("Failed to delete state '{$key}' in store '{$storeName}'", previous: $e);
            }
        }
    }

    /**
     * Saves an object where each property is a key in the store.
     *
     * @param object $item The item to store as keys
     * @param string $prefix Prefix keys with this string
     * @param array<array-key, mixed>|null $metadata Metadata
     * @param Consistency|null $consistency Consistency level
     */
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
        try {
            $this->state->saveBulk($store->name, $items);
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save object state to store '{$store->name}'", previous: $e);
        }
        if ($loaded !== null) {
            $this->objMap[$item] = $loaded->spend();
        }
    }

    /**
     * Load keys into an object
     *
     * @param object $into The object to load keys into
     * @param string $prefix The prefix of the keys
     * @param int $parallelism The amount of keys to load at one time
     * @param array<array-key, mixed> $metadata Metadata to pass to the store
     *
     * @return void The loaded object
     */
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        $reflection = new \ReflectionClass($into);
        $store = self::getDescription($reflection);
        $transactional = $into instanceof TransactionalState;
        $properties = $transactional
            ? DeclaredProperties::of($reflection)
            : $reflection->getProperties(\ReflectionProperty::IS_PUBLIC);
        $keys = array_map(static fn(string $key): string => $prefix . $key, array_column($properties, 'name'));
        $requestedKeys = $transactional ? array_fill_keys($keys, true) : null;
        $values = [];
        $etags = [];
        $results = $this->state->getBulk(
            $store->name,
            $keys,
            $parallelism,
            $metadata,
        );
        foreach ($results as $key => $item) {
            if ($requestedKeys !== null && !array_key_exists($key, $requestedKeys)) {
                continue;
            }
            if ($item->error !== null) {
                throw new DaprException("Failed to load state '{$key}' from store '{$store->name}': {$item->error}");
            }
            if (!$item->found) {
                continue;
            }
            $property = substr($key, strlen($prefix));
            $values[$property] = Hydrator::resolveFromProperty($reflection->getProperty($property), $item->value);
            $etags[$property] = $item->etag;
        }

        foreach (array_keys($values) as $property) {
            // @mago-expect analysis:string-member-selector — Hydration targets reflected public properties
            // @mago-expect analysis:ambiguous-object-property-access — The target class is supplied at runtime
            $into->$property = $values[$property];
        }

        $this->objMap[$into] = new ObjectEtags($etags);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function executeTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->state->transaction($storeName, $operations, $metadata);
    }

    /** @return array<string, int|string|null> */
    public function getEtagsForObject(object $obj): array
    {
        $loaded = $this->objMap[$obj] ?? null;

        return $loaded === null ? [] : $loaded->etags;
    }
}
