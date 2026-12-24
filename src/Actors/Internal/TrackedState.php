<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Transaction;
use ReflectionClass;
use ReflectionProperty;

/**
 * EXPERIMENT, see EXPERIMENT.md. A plain state object with the JSON that each of its properties had when it was loaded or
 * last saved. What differs from that JSON is a change.
 *
 * @internal
 */
final class TrackedState
{
    /** @var array<string, ReflectionProperty> */
    private array $properties = [];

    /** @var array<string, ?string> JSON by property; null for a property without a value */
    private array $saved;

    /**
     * @var array<string, array{array, string}> arrays as they came from the store, with their JSON. They have no objects, so
     *                                          an array that is identical was not changed; PHP sees that without reading it.
     */
    private array $untouched = [];

    /** @var array<string, ?string> JSON of the values that a new object has */
    private array $defaults;

    /** @var array<string, ?string> what the save in flight, or the last one, has sent */
    private array $sent = [];

    /** @var array<string, true> keys whose save failed: the store may or may not have the value that was sent */
    private array $uncertain = [];

    /**
     * @param array<string, mixed> $values decoded JSON of the keys that exist
     */
    public function __construct(
        public readonly object $object,
        array $values,
    ) {
        foreach (self::properties(new ReflectionClass($object)) as $property) {
            $this->properties[$property->getName()] = $property;
        }
        $this->defaults = $this->snapshot();
        foreach (array_keys($values) as $name) {
            $this->assign($name, $values[$name]);
            $value = $this->properties[$name]->getValue($object);
            if (is_array($value)) {
                $this->untouched[$name] = [$value, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            }
        }
        // Not the JSON from the store: its numbers and dates may be written in another way than ours.
        $this->saved = $this->snapshot();
    }

    /** @return list<ReflectionProperty> those with a value of their own, which leaves out computed ones */
    public static function properties(ReflectionClass $class): array
    {
        return array_values(array_filter(
            DeclaredProperties::of($class),
            static fn(ReflectionProperty $property): bool => !$property->isVirtual(),
        ));
    }

    public function stage(): Transaction
    {
        $transaction = new Transaction();
        $now = $this->snapshot();
        foreach ($now as $name => $json) {
            if ($json === $this->saved[$name] && !isset($this->uncertain[$name])) {
                continue;
            }
            if ($json !== null) {
                // Decoded again, so that a write during the save cannot change what is sent.
                $transaction->upsert($name, json_decode($json, false, 512, JSON_THROW_ON_ERROR));
            } else {
                $transaction->delete($name);
            }
            $this->uncertain[$name] = true;
        }
        $this->sent = $now;

        return $transaction;
    }

    /** The sidecar has confirmed what {@see stage()} returned. A write since then stays a change for the next save. */
    public function acknowledge(): void
    {
        $this->saved = $this->sent;
        $this->uncertain = [];
        foreach ($this->sent as $name => $json) {
            if ($json === null && !$this->properties[$name]->isInitialized($this->object)) {
                $this->saved[$name] = $this->defaults[$name];
                $this->restore($name);
            }
        }
    }

    /** @return list<string> properties that were written after they had been sent */
    public function unsaved(): array
    {
        return array_values(array_filter(
            array_keys($this->properties),
            fn(string $name): bool => !$this->isSaved($name),
        ));
    }

    private function isSaved(string $name): bool
    {
        try {
            return $this->encode($name) === $this->saved[$name];
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            return false; // What has no JSON did not come from the store.
        }
    }

    /** Gives every changed property its last saved value, in the same object. */
    public function rollBack(): void
    {
        foreach ($this->unsaved() as $name) {
            $this->restore($name);
        }
    }

    /**
     * After a rollback, reads the keys again whose save has failed, because their last saved value is not known.
     *
     * @param \Closure(list<string>): array<string, mixed> $load
     */
    public function refresh(\Closure $load): void
    {
        $names = array_keys($this->uncertain);
        $values = $names === [] ? [] : $load($names);
        foreach ($names as $name) {
            if (!$this->isSaved($name)) {
                continue; // Another task has changed it in the meantime.
            }
            if (array_key_exists($name, $values)) {
                $this->assign($name, $values[$name]);
                $this->saved[$name] = $this->encode($name);
            } else {
                $this->saved[$name] = $this->defaults[$name];
                $this->restore($name);
            }
            unset($this->uncertain[$name]);
        }
    }

    /** @return array<string, ?string> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (array_keys($this->properties) as $name) {
            $snapshot[$name] = $this->encode($name);
        }

        return $snapshot;
    }

    private function encode(string $name): ?string
    {
        $property = $this->properties[$name];

        if (!$property->isInitialized($this->object)) {
            return null;
        }
        $value = $property->getValue($this->object);
        [$untouched, $json] = $this->untouched[$name] ?? [null, ''];

        return $untouched !== null && $value === $untouched ? $json : JsonHelper::encode($value);
    }

    private function assign(string $name, mixed $value): void
    {
        $property = $this->properties[$name];
        try {
            $property->setValue($this->object, Hydrator::resolveFromProperty($property, $value));
        } catch (\TypeError|\InvalidArgumentException $mismatch) {
            throw new \InvalidArgumentException(
                "The stored value of '{$name}' does not fit " . $this->object::class . ": {$mismatch->getMessage()}",
                previous: $mismatch,
            );
        }
    }

    private function restore(string $name): void
    {
        $json = $this->saved[$name];
        if ($json === null) {
            unset($this->object->{$name});

            return;
        }
        $this->assign($name, JsonHelper::decode($json));
    }
}
