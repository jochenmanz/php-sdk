<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\Internal\PathSegment;
use Dapr\Helpers\Internal\JsonHelper;

/** @internal Request shapes shared by the alpha vector and search handlers. */
final class AlphaRequest
{
    /**
     * Builds `/v1.0-alpha1/{family}/{segments}`. Each segment is percent-encoded individually, so pass literal words
     * (`collections`, `vectors`) and dynamic values as separate arguments.
     *
     * @throws \InvalidArgumentException for an empty, `.`, or `..` segment (prevents path traversal)
     */
    public static function path(string $family, string ...$segments): string
    {
        return '/v1.0-alpha1/' . $family . '/' . implode('/', array_map(PathSegment::encode(...), $segments));
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{body: string}
     */
    public static function json(array $fields): array
    {
        return [
            'body' => JsonHelper::encode((object) $fields),
        ];
    }
}
