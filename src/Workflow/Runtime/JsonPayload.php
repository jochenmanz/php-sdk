<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Google\Protobuf\StringValue;

/**
 * Inputs, outputs and event data cross the sidecar as JSON inside a `StringValue`. This is the one
 * place that turns them into PHP values and back.
 *
 * @psalm-type JsonValue = null|bool|int|float|string|array<array-key, mixed>
 */
final class JsonPayload
{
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
     * `null` stays absent. A value that has no JSON form is left out as well.
     */
    public static function encode(mixed $value): ?StringValue
    {
        if ($value === null) {
            return null;
        }

        $json = json_encode($value);
        if ($json === false) {
            return null;
        }

        return new StringValue()->setValue($json);
    }
}
