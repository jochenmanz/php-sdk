<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\Cache\CacheInterface;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * Typed reads of the `dapr` config block for {@see DaprServiceProvider} and its factories. Each failure names the key.
 *
 * @internal
 */
final class ProviderSettings
{
    public static function repository(Container $app): ConfigRepository
    {
        $config = $app->make('config');

        return $config instanceof ConfigRepository
            ? $config
            : throw new LogicException(
                'The Dapr provider needs the `config` service to be an Illuminate config repository',
            );
    }

    /**
     * The `dapr` block of the config, which the settings readers validate.
     *
     * @return array<array-key, mixed>
     */
    public static function dapr(Container $app): array
    {
        /** @var mixed $settings */
        $settings = self::repository($app)->get('dapr', []);

        return is_array($settings) ? $settings : [];
    }

    public static function nullableBool(Container $app, string $key): ?bool
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::repository($app)->get($key);
        if ($value === null || is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException("Config value '{$key}' must be a boolean or null");
    }

    public static function nullableInt(Container $app, string $key): ?int
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::repository($app)->get($key);
        if ($value === null || is_int($value)) {
            return $value;
        }

        throw new InvalidArgumentException("Config value '{$key}' must be an integer or null");
    }

    public static function string(Container $app, string $key, string $default): string
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::repository($app)->get($key, $default);
        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException("Config value '{$key}' must be a string");
    }

    public static function actorCache(mixed $cache): CacheInterface
    {
        return $cache instanceof CacheInterface
            ? $cache
            : throw new InvalidArgumentException(
                "Config value 'dapr.actors_config.cache_class' must implement CacheInterface",
            );
    }
}
