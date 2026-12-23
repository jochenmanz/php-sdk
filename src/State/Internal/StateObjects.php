<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\State\StateItem;

/**
 * Reads and writes objects whose public properties are state keys, and remembers the ETags each one was loaded with.
 *
 * @internal shared by `StateManager` and `TransactionalState`
 */
// @mago-expect lint:cyclomatic-complexity — reading, saving and committing one object belong together
final class StateObjects
{
    /** @var \WeakMap<object, ObjectEtags> */
    private \WeakMap $etags;

    public function __construct(
        private readonly StateHandler $state,
    ) {
        $this->etags = new \WeakMap();
    }

    /**
     * Fetches the keys of `$into` without changing it. Because the calling task may suspend here, callers guarding
     * object state must reject writes until {@see apply()} completes.
     *
     * @param array<string, string|int|float|bool> $metadata
     */
    public function read(object $into, string $prefix, int $parallelism, array $metadata): LoadedObject
    {
        $reflection = new \ReflectionClass($into);
        $store = DeclaredStore::of($reflection);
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

        return new LoadedObject($values, $etags, $prefix)->convertedTo($reflection);
    }

    public function apply(object $into, LoadedObject $loaded): void
    {
        foreach (array_keys($loaded->values) as $property) {
            // @mago-expect analysis:string-member-selector — Hydration targets reflected public properties
            // @mago-expect analysis:ambiguous-object-property-access — The target class is supplied at runtime
            $into->$property = $loaded->values[$property];
        }

        $this->etags[$into] = new ObjectEtags($loaded->etags, prefix: $loaded->prefix);
    }

    /**
     * @param array<string, string|int|float|bool>|null $metadata
     */
    public function save(object $item, string $prefix, ?array $metadata, ?Consistency $consistency): void
    {
        $reflection = new \ReflectionClass($item);
        $store = DeclaredStore::of($reflection);
        // ETags apply only to the keys they were loaded under.
        $loaded = $this->etags[$item] ?? null;
        $loaded = $loaded?->prefix === $prefix ? $loaded : null;
        // An explicit last-write save sends no ETags. Every other one must not reuse spent ones.
        $sent = $consistency?->isFirstWrite() === false ? null : $loaded;
        $sent?->assertFresh($item::class);
        $consistency ??= $store->consistency;

        $items = [];
        foreach (DeclaredProperties::of($reflection) as $property) {
            $key = $property->getName();
            $etag = $sent->etags[$key] ?? null;
            $items[] = new StateItem(
                $prefix . $key,
                $property->getValue($item),
                $consistency,
                $etag === null ? null : (string) $etag,
                $metadata ?? [],
            );
        }
        try {
            $this->state->save($store->name, ...$items);
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save object state to store '{$store->name}'", previous: $e);
        }
        $this->spend($item, $loaded);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations the changes of `$object`
     * @param array<string, string|int|float|bool> $metadata
     */
    public function transact(object $object, string $storeName, array $operations, array $metadata): void
    {
        $loaded = TransactionOperations::carriesEtag($operations) ? $this->etags[$object] ?? null : null;
        $loaded?->assertFresh($object::class);
        $this->state->transaction($storeName, $operations, $metadata);
        $this->spend($object, $loaded);
    }

    /** @return array<string, int|string|null> */
    public function etagsOf(object $object): array
    {
        $loaded = $this->etags[$object] ?? null;

        return $loaded === null ? [] : $loaded->etags;
    }

    /**
     * Marks the ETags that a write has replaced as spent. A concurrent load may have brought newer ones while the write
     * was suspended; those stay.
     */
    private function spend(object $object, ?ObjectEtags $loaded): void
    {
        if ($loaded !== null && ($this->etags[$object] ?? null) === $loaded) {
            $this->etags[$object] = $loaded->spend();
        }
    }
}
