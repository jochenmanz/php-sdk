<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\DeclaredStore;
use Dapr\State\Internal\ObjectEtags;

/**
 * Reads and writes objects whose public properties are keys. For single keys, use the {@see StateHandler} of the client.
 */
// @mago-expect lint:cyclomatic-complexity — loading and saving an object belong together
final class StateManager
{
    /** @var \WeakMap<object, ObjectEtags> what each object was loaded with */
    private \WeakMap $etags;

    public function __construct(
        private readonly StateHandler $state,
    ) {
        $this->etags = new \WeakMap();
    }

    /**
     * Writes every key, but not all or none: when the store rejects one, others may have been written.
     *
     * @param array<string, string|int|float|bool>|null $metadata
     *
     * @throws \Dapr\Exceptions\EtagConflict when another process has saved the object since it was loaded
     * @throws \Dapr\Exceptions\IllegalStateTransition if the object was saved since it was loaded
     */
    public function saveObject(
        object $item,
        string $prefix = '',
        ?array $metadata = null,
        ?Consistency $consistency = null,
    ): void {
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
        foreach (self::keys($reflection) as $property) {
            $key = $property->getName();
            $items[] = new StateItem(
                $prefix . $key,
                $property->getValue($item),
                $consistency,
                $sent->etags[$key] ?? null,
                $metadata ?? [],
            );
        }
        $this->state->save($store->name, ...$items);

        // A concurrent load may have brought newer ETags while the save was suspended; those stay.
        if ($loaded !== null && ($this->etags[$item] ?? null) === $loaded) {
            $this->etags[$item] = $loaded->spend();
        }
    }

    /**
     * Fills the public properties of `$into` with the keys that exist. A failed load leaves the object as it was.
     *
     * @param array<string, string|int|float|bool> $metadata
     *
     * @throws DaprException when a key could not be read
     * @throws \TypeError if a stored value does not fit its property
     */
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        $reflection = new \ReflectionClass($into);
        $store = DeclaredStore::of($reflection);
        $properties = [];
        foreach (self::keys($reflection) as $property) {
            $properties[$prefix . $property->getName()] = $property;
        }
        // Takes the values first, so that one that does not fit its property leaves `$into` as it was.
        $probe = $reflection->newInstanceWithoutConstructor();
        $values = [];
        $etags = [];
        foreach ($this->state->getBulk(
            $store->name,
            array_keys($properties),
            $parallelism,
            $metadata,
        ) as $key => $item) {
            $property = $properties[$key] ?? null;
            if ($property === null) {
                continue;
            }
            if ($item->error !== null) {
                throw new DaprException("Failed to load state '{$key}' from store '{$store->name}': {$item->error}");
            }
            if (!$item->found) {
                continue;
            }
            // @mago-expect analysis:mixed-assignment — stored values have any type
            $values[$key] = Hydrator::resolveFromProperty($property, $item->value);
            $property->setValue($probe, $values[$key]);
            $etags[$property->getName()] = $item->etag;
        }

        foreach ($values as $key => $value) {
            // Reflection converts as PHP does without strict types: 1.x stored numbers as text, and "42" fills an `int`.
            $properties[$key]->setValue($into, $value);
        }
        $this->etags[$into] = new ObjectEtags($etags, prefix: $prefix);
    }

    /**
     * A computed property is no key: its value follows from the others, and nothing could be loaded into it.
     *
     * @return list<\ReflectionProperty>
     */
    private static function keys(\ReflectionClass $reflection): array
    {
        return array_values(array_filter(DeclaredProperties::of($reflection), DeclaredProperties::isWritable(...)));
    }
}
