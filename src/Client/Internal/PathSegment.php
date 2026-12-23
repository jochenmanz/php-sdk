<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * Encodes caller-supplied identifiers as URL path segments.
 *
 * `rawurlencode()` leaves `.` and `..` intact and returns `""` for empty strings, which would let a caller traverse
 * outside the intended API path. Both are rejected before building a request.
 *
 * @internal
 */
final class PathSegment
{
    /**
     * @throws \InvalidArgumentException for an empty, `.` or `..` identifier
     */
    public static function encode(string $value, string $name = 'path segment'): string
    {
        if (in_array($value, ['', '.', '..'], true)) {
            throw new \InvalidArgumentException("The {$name} '{$value}' is not a valid identifier");
        }

        return rawurlencode($value);
    }

    /**
     * Encodes a multi-segment path such as an invoked method name: `/` delimiters are preserved, reserved characters
     * within each segment are encoded, and `.`/`..` segments are rejected to prevent path traversal.
     *
     * @throws \InvalidArgumentException when empty or containing a `.` or `..` segment
     */
    public static function encodePath(string $value, string $name = 'path'): string
    {
        if ($value === '') {
            throw new \InvalidArgumentException("The {$name} must not be empty");
        }
        $segments = explode('/', $value);
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException("The {$name} '{$value}' must not contain a '{$segment}' segment");
            }
        }

        return implode('/', array_map(rawurlencode(...), $segments));
    }
}
