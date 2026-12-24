<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * Reads an environment variable from the process environment, falling back to `$_SERVER`, `$_ENV` and then the
 * configuration of the framework. php-fpm and framework `.env` loaders may populate only one of these sources.
 *
 * @internal
 */
final class Environment
{
    /** @var array<array-key, string> */
    private static array $configured = [];

    private function __construct() {}

    /**
     * Keeps the values of a configuration that was cached, because Laravel does not load the `.env` file then. The
     * environment wins over them: the cache may come from a build that had other values, or none.
     *
     * @param array<array-key, mixed> $values by the name of the variable
     */
    public static function fallBackTo(#[\SensitiveParameter] array $values): void
    {
        self::$configured = array_filter($values, is_string(...));
    }

    /**
     * @return non-empty-string|null null when unset or empty in all sources
     */
    public static function get(string $name): ?string
    {
        foreach ([
            getenv($name),
            $_SERVER[$name] ?? null,
            $_ENV[$name] ?? null,
            self::$configured[$name] ?? null,
        ] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
