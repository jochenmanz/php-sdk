<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * Turns a caller-supplied identifier into one URL path segment.
 *
 * `rawurlencode()` leaves `.` and `..` alone and encodes nothing for an empty string, so such a name would reach the
 * sidecar as a dot segment (which a proxy or the sidecar's router resolves, climbing out of the intended path) or as
 * an empty one. Both are rejected here, before any request is built.
 *
 * @internal
 */
final class PathSegment
{
    /**
     * @param string $name Describes the identifier in the exception message.
     *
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
     * Encodes a multi-segment path such as an invoked method name: `/` separates segments and stays, every other
     * reserved character is encoded, and a `.` or `..` segment is rejected so the name cannot leave its path.
     *
     * @throws \InvalidArgumentException for an empty name or one with a `.` or `..` segment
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
