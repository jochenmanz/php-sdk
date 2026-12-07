<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Helpers\JsonHelper;
use Google\Protobuf\StringValue;

/**
 * Inputs, outputs and event data cross the sidecar as JSON inside a `StringValue`. This is the one
 * place that turns them into PHP values and back.
 *
 * @psalm-type JsonValue = null|bool|int|float|string|array<array-key, mixed>
 */
final class JsonPayload
{
    private const int MAX_DEPTH = 512;

    /**
     * An absent or empty payload is `null`. Text that is not valid JSON is kept as the raw string.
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
     * `null` stays absent.
     *
     * @throws \JsonException When the value cannot be encoded as JSON
     */
    public static function encode(mixed $value): ?StringValue
    {
        if ($value === null) {
            return null;
        }

        $active = [];

        return new StringValue()->setValue(json_encode(self::withDurations($value, $active, 0), JSON_THROW_ON_ERROR));
    }

    /**
     * Replaces each `DateInterval` with its ISO 8601 duration string, the form the hydrator reads back; json_encode
     * would write its internal properties instead. Each `JsonSerializable` is materialized once so `json_encode`
     * encodes that exact result rather than invoking `jsonSerialize()` a second time. Every other value is returned
     * as it came, so it encodes as before.
     *
     * @param array<int|string, bool> $active
     * @throws \JsonException When recursion or maximum depth is exceeded
     */
    private static function withDurations(mixed $value, array &$active, int $depth): mixed
    {
        if ($value instanceof \DateInterval) {
            return JsonHelper::formatInterval($value);
        }
        if (is_array($value)) {
            self::guardDepth($depth);

            return self::arrayWithDurations($value, $active, $depth + 1);
        }
        if (!is_object($value)) {
            return $value;
        }

        return self::objectWithDurations($value, $active, $depth);
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function objectWithDurations(object $value, array &$active, int $depth): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::jsonSerializableWithDurations($value, $active, $depth);
        }
        if ($value instanceof \DateTimeInterface || $value instanceof \UnitEnum) {
            return $value;
        }

        return self::guardCycle(spl_object_id($value), $active, static function () use (
            $value,
            &$active,
            $depth,
        ): object {
            return self::publicPropertiesWithDurations($value, $active, $depth);
        });
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function jsonSerializableWithDurations(\JsonSerializable $value, array &$active, int $depth): mixed
    {
        return self::guardCycle(spl_object_id($value), $active, static function () use (
            $value,
            &$active,
            $depth,
        ): mixed {
            // @mago-expect analysis:mixed-assignment — JsonSerializable::jsonSerialize() is mixed by contract.
            $serialized = $value->jsonSerialize();
            if ($serialized === $value) {
                return self::publicPropertiesWithDurations($value, $active, $depth);
            }

            return self::withDurations($serialized, $active, $depth);
        });
    }

    /**
     * @param array<int|string, bool> $active
     * @throws \JsonException
     */
    private static function publicPropertiesWithDurations(object $value, array &$active, int $depth): object
    {
        self::guardDepth($depth);

        return (object) self::arrayWithDurations(get_object_vars($value), $active, $depth + 1);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<int|string, bool> $active
     * @return array<array-key, mixed>
     * @throws \JsonException
     */
    private static function arrayWithDurations(array $value, array &$active, int $nextDepth): array
    {
        $converted = [];
        foreach (array_keys($value) as $key) {
            $refId = \ReflectionReference::fromArrayElement($value, $key)?->getId();
            $converted[$key] = self::guardCycle($refId, $active, static function () use (
                $value,
                $key,
                &$active,
                $nextDepth,
            ): mixed {
                return self::withDurations($value[$key], $active, $nextDepth);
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
}
