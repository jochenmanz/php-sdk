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
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\LoadedObject;
use Dapr\State\Internal\ObjectEtags;
use Dapr\State\Internal\StateHelpers;
use Dapr\State\Internal\TransactionOperations;

// @mago-expect lint:cyclomatic-complexity — every persistence failure path is reported as an exception here
// @mago-expect lint:too-many-methods — the object, bulk and transaction entry points share one ETag map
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
        $item = $this->state->get($storeName, $key, consistency: $consistency, metadata: $metadata);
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
                $this->state->delete($storeName, new DeleteTransactionRequest($key, metadata: $metadata));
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
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition for a TransactionalState that begin() has opened: commit() writes it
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
        // ETags belong to the keys they were loaded under: a save under another prefix has none to send
        $loaded = $this->objMap[$item] ?? null;
        $loaded = $loaded?->prefix === $prefix ? $loaded : null;
        // A save that sends the ETags, whether asked for first-write or defaulted to it, must not reuse spent ones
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
        // The save waited for the store: a load may have installed fresher ETags since. Only the ETags this save used
        // are spent.
        if ($loaded !== null && ($this->objMap[$item] ?? null) === $loaded) {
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
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition for a TransactionalState that begin() has opened
     */
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        TransactionalState::assertOutsideTransaction($into, 'loadObject');
        $this->applyObject($into, $this->readObject($into, $prefix, $parallelism, $metadata));
    }

    /**
     * The waiting half of {@see loadObject()}: reads the keys and touches nothing of `$into`. Under the scheduler the
     * calling task suspends here, so a caller that guards its object must refuse writes until {@see applyObject()}.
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
     * The synchronous half of {@see loadObject()}: assigns what was read and remembers its ETags.
     *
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
     * Executes a transaction built from the object's ETags, refusing to resend spent ETags and spending the snapshot
     * only when the transaction actually carried an ETag.
     *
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
        // The transaction waited for the store: a load may have installed fresher ETags since. Only a snapshot whose
        // ETags were actually sent by this transaction is spent.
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
