<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * Reads an environment variable from the process environment, falling back to `$_SERVER` and then `$_ENV`.
 * php-fpm and framework `.env` loaders may populate only one of these sources.
 *
 * @internal
 */
final class Environment
{
    private function __construct() {}

    /**
     * @return non-empty-string|null null when unset or empty in all sources
     */
    public static function get(string $name): ?string
    {
        foreach ([getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
