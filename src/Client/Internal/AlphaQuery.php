<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/** @internal Protobuf Struct fields must encode as JSON objects even when empty. */
final class AlphaQuery
{
    /** @param array<array-key, mixed> $query */
    public static function json(array $query): object
    {
        foreach (['filter', 'native', 'vector'] as $field) {
            if (!is_array($query[$field] ?? null)) {
                continue;
            }
            $query[$field] = (object) $query[$field];
        }
        return (object) $query;
    }
}
