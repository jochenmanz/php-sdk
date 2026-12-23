<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DeleteStateFailure;
use Dapr\Exceptions\EtagConflict;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\LoadedObject;
use Dapr\State\Internal\ObjectEtags;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\TransactionOperations;

// @mago-expect lint:cyclomatic-complexity — all persistence failure paths are mapped to exceptions here
// @mago-expect lint:too-many-methods — object, bulk, and transaction entry points share one ETag map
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

    public function save(string $storeName, StateItem $item): void
    {
        if ($item->etag === null) {
            $this->state->save($storeName, $item);
            return;
        }
        try {
            $this->state->save($storeName, $item);
        } catch (EtagConflict $e) {
            throw new SaveStateFailure(
                "State '{$item->key}' in store '{$storeName}' changed since it was read (ETag mismatch)",
                previous: $e,
            );
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save state '{$item->key}' in store '{$storeName}'", previous: $e);
        }
    }

    /**
     * @param array<array-key, mixed> $metadata
     */
    public function get(
        string $storeName,
        string $key,
        mixed $defaultValue = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): StateItem {
        $item = $this->state->get($storeName, $key, consistency: $consistency, metadata: $metadata);
        return new StateItem($key, $item->value ?? $defaultValue, $consistency, $item->etag ?? '', $metadata);
    }

    /**
     * @param list<string> $keys
     * @param array<array-key, mixed> $metadata
     */
    public function deleteKeys(string $storeName, array $keys, array $metadata = []): void
    {
        foreach ($keys as $key) {
            try {
                $this->state->delete($storeName, new DeleteTransactionRequest($key, metadata: $metadata));
            } catch (DaprException $e) {
                throw new DeleteStateFailure("Failed to delete state '{$key}' in store '{$storeName}'", previous: $e);
            }
        }
    }

    /**
     * @param array<array-key, mixed>|null $metadata
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition if `$item` is an open `TransactionalState` (use `commit()`)
     */
    public function saveObject(
        object $item,
        string $prefix = '',
        ?array $metadata = null,
        ?Consistency $consistency = null,
    ): void {
        TransactionalState::assertOutsideTransaction($item, 'saveObject');
        $reflection = new \ReflectionClass($item);
        $store = self::getDescription($reflection);
        $unconditional = $consistency?->isFirstWrite() === false;
        $consistency ??= $store->defaultConsistency();
        // ETags apply only to the keys they were loaded under.
        $loaded = $this->objMap[$item] ?? null;
        $loaded = $loaded?->prefix === $prefix ? $loaded : null;
        // Prevent reusing spent ETags whenever this save sends them (explicitly or by default).
        if (!$unconditional) {
            $loaded?->assertFresh($item::class);
        }
        $keys = $unconditional ? [] : $loaded->etags ?? [];
        $items = [];
        foreach (DeclaredProperties::of($reflection) as $property) {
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
            $this->state->save($store->name, ...$items);
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save object state to store '{$store->name}'", previous: $e);
        }
        // A concurrent load may have replaced $loaded while suspended; mark only the snapshot we used as spent.
        if ($loaded !== null && ($this->objMap[$item] ?? null) === $loaded) {
            $this->objMap[$item] = $loaded->spend();
        }
    }

    /**
     * @param array<array-key, mixed> $metadata
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition if `$into` is an open `TransactionalState`
     */
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        TransactionalState::assertOutsideTransaction($into, 'loadObject');
        $this->applyObject($into, $this->readObject($into, $prefix, $parallelism, $metadata));
    }

    /**
     * Read phase of {@see loadObject()}: fetches keys without mutating `$into`. Because the calling task may
     * suspend here, callers guarding object state must reject writes until {@see applyObject()} completes.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @internal part of {@see TransactionalState::begin()}
     */
    public function readObject(object $into, string $prefix, int $parallelism, array $metadata): LoadedObject
    {
        $reflection = new \ReflectionClass($into);
        $store = self::getDescription($reflection);
        $properties = DeclaredProperties::of($reflection);
        $keys = array_map(static fn(string $key): string => $prefix . $key, array_column($properties, 'name'));
        $requestedKeys = array_fill_keys($keys, true);
        $values = [];
        $etags = [];
        $results = $this->state->getBulk($store->name, $keys, $parallelism, $metadata);
        foreach ($results as $key => $item) {
            if (!array_key_exists($key, $requestedKeys)) {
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

        return new LoadedObject($values, $etags, $prefix);
    }

    /**
     * @internal part of {@see TransactionalState::begin()}
     */
    public function applyObject(object $into, LoadedObject $loaded): void
    {
        foreach (array_keys($loaded->values) as $property) {
            // @mago-expect analysis:string-member-selector — Hydration targets reflected public properties
            // @mago-expect analysis:ambiguous-object-property-access — The target class is supplied at runtime
            $into->$property = $loaded->values[$property];
        }

        $this->objMap[$into] = new ObjectEtags($loaded->etags, prefix: $loaded->prefix);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function executeTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->state->transaction($storeName, $operations, $metadata);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     *
     * @internal part of {@see TransactionalState::commit()}
     */
    public function executeObjectTransaction(object $obj, string $storeName, array $operations, array $metadata): void
    {
        $loaded = TransactionOperations::carriesEtag($operations) ? $this->objMap[$obj] ?? null : null;
        $loaded?->assertFresh($obj::class);
        $this->state->transaction($storeName, $operations, $metadata);
        // A concurrent load may have replaced $loaded while suspended; mark only the snapshot we used as spent.
        if ($loaded !== null && ($this->objMap[$obj] ?? null) === $loaded) {
            $this->objMap[$obj] = $loaded->spend();
        }
    }

    /** @return array<string, int|string|null> */
    public function getEtagsForObject(object $obj): array
    {
        $loaded = $this->objMap[$obj] ?? null;

        return $loaded === null ? [] : $loaded->etags;
    }
}
