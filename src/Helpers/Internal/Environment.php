<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * How the SDK reads an environment variable: from the process, else from `$_SERVER`, else from `$_ENV`. php-fpm and the
 * `.env` loaders of frameworks may put a variable into only one of them.
 *
 * @internal
 */
final class Environment
{
    private function __construct() {}

    /**
     * @return non-empty-string|null null when it is unset or empty everywhere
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
