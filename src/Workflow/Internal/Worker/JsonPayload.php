<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Helpers\Internal\Iso8601Interval;
use Dapr\Helpers\Internal\JsonHelper;

/**
 * Serializes and deserializes workflow inputs, outputs, and event payloads across the sidecar JSON boundary.
 *
 * @internal
 */
final class JsonPayload
{
    private const int MAX_DEPTH = 512;

    /**
     * Returns `null` for absent or empty payloads; preserves invalid JSON as its raw string.
     *
     * @return null|bool|int|float|string|array<array-key, mixed>
     */
    public static function decode(?string $json): bool|int|float|string|array|null
    {
        if ($json === null || $json === '') {
            return null;
        }

        try {
            // @mago-expect analysis:mixed-return-statement — json_decode() is typed mixed; with assoc=true it yields exactly the declared JSON value types
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $json;
        }
    }

    /**
     * Returns `null` unchanged instead of encoding it.
     *
     * @throws \JsonException When the value cannot be encoded as JSON
     */
    public static function encode(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode(self::snapshot($value), JSON_THROW_ON_ERROR);
    }

    /**
     * A copy with what {@see encode()} writes, which later changes of the objects in the value do not reach.
     *
     * @throws \JsonException When the value contains itself or is nested too deeply
     */
    public static function snapshot(mixed $value): mixed
    {
        $active = [];

        return is_array($value) || is_object($value) ? self::withIsoTimes($value, $active, 0) : $value;
    }

    /**
     * Replaces each date and `DateInterval` with its ISO 8601 string (the format the hydrator reads back), since
     * `json_encode` would otherwise serialize internal properties. Each `JsonSerializable` is materialized once so
     * `json_encode` uses that exact result instead of invoking `jsonSerialize()` twice. All other values pass through
     * unchanged.
     *
     * @param array<int|string, bool> $active
     * @throws \JsonException When recursion or maximum depth is exceeded
     */
    private static function withIsoTimes(mixed $value, array &$active, int $depth): mixed
    {
        if ($value instanceof \DateInterval) {
            return Iso8601Interval::format($value);
        }
        if (is_array($value)) {
            self::guardDepth($depth);

            return self::arrayWithIsoTimes($value, $active, $depth + 1);
        }
        if (!is_object($value)) {
            return $value;
        }

        return self::objectWithIsoTimes($value, $active, $depth);
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function objectWithIsoTimes(object $value, array &$active, int $depth): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::jsonSerializableWithIsoTimes($value, $active, $depth);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(JsonHelper::DATE_FORMAT);
        }
        if ($value instanceof \UnitEnum) {
            return $value;
        }

        return self::guardCycle(spl_object_id($value), $active, static function () use (
            $value,
            &$active,
            $depth,
        ): object {
            return self::publicPropertiesWithIsoTimes($value, $active, $depth);
        });
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function jsonSerializableWithIsoTimes(\JsonSerializable $value, array &$active, int $depth): mixed
    {
        return self::guardCycle(spl_object_id($value), $active, static function () use (
            $value,
            &$active,
            $depth,
        ): mixed {
            // @mago-expect analysis:mixed-assignment — JsonSerializable::jsonSerialize() is mixed by contract.
            $serialized = $value->jsonSerialize();
            if ($serialized === $value) {
                return self::publicPropertiesWithIsoTimes($value, $active, $depth);
            }

            return self::withIsoTimes($serialized, $active, $depth);
        });
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function publicPropertiesWithIsoTimes(object $value, array &$active, int $depth): object
    {
        self::guardDepth($depth);

        return (object) self::arrayWithIsoTimes(get_object_vars($value), $active, $depth + 1);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<int|string, bool> $active
     * @return array<array-key, mixed>
     * @throws \JsonException
     */
    private static function arrayWithIsoTimes(array $value, array &$active, int $nextDepth): array
    {
        $converted = [];
        // @mago-expect analysis:mixed-assignment — JSON values have any type
        foreach ($value as $key => $entry) {
            if (!is_array($entry) && !is_object($entry)) {
                $converted[$key] = $entry; // only arrays and objects can contain a duration or themselves
                continue;
            }
            $refId = \ReflectionReference::fromArrayElement($value, $key)?->getId();
            $converted[$key] = self::guardCycle($refId, $active, static function () use (
                $value,
                $key,
                &$active,
                $nextDepth,
            ): mixed {
                return self::withIsoTimes($value[$key], $active, $nextDepth);
            });
        }

        return $converted;
    }

    /**
     * @throws \JsonException
     */
    private static function guardDepth(int $depth): void
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new \JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }
    }

    /**
     * @template T
     * @param array<int|string, bool> $active
     * @param \Closure(): T           $step
     * @return T
     * @throws \JsonException
     */
    private static function guardCycle(int|string|null $id, array &$active, \Closure $step): mixed
    {
        if ($id === null) {
            return $step();
        }
        if (array_key_exists($id, $active)) {
            throw new \JsonException('Recursion detected', JSON_ERROR_RECURSION);
        }
        $active[$id] = true;
        try {
            return $step();
        } finally {
            unset($active[$id]);
        }
    }

    /**
     * @return array{value: string}|null the message of the protocol that holds a value
     */
    public static function wrapped(mixed $value): ?array
    {
        $json = self::encode($value);

        return $json === null ? null : ['value' => $json];
    }
}
