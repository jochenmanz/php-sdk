<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\ReentrantConfig;
use DateInterval;
use Exception;
use InvalidArgumentException;

/**
 * Reads the actor part of `config/dapr.php` (`actors` and `actors_config`) into the value objects `ActorConfig` takes,
 * with the same semantics as the Symfony bundle's configuration. Laravel has no config schema, so this is where an
 * invalid value fails: with an {@see InvalidArgumentException} that names the key, when `ActorConfig` is first
 * resolved.
 */
// @mago-expect lint:cyclomatic-complexity — one validator for one config block; splitting it would scatter the rules
final readonly class ActorSettingsReader
{
    /**
     * @param array<array-key, mixed> $config the whole `dapr` block
     */
    public function __construct(
        private array $config,
    ) {}

    /**
     * @return array<string, class-string> Dapr actor type => actor class
     *
     * @throws InvalidArgumentException when an entry has no existing class, or two entries have one type
     */
    public function actors(): array
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $entries = $this->config['actors'] ?? [];
        if (!is_array($entries)) {
            throw new InvalidArgumentException(
                'dapr.actors must be a list of [\'class\' => ..., \'type\' => ...] entries',
            );
        }

        $actors = [];
        // @mago-expect analysis:mixed-assignment — Laravel config entries are untyped; each entry is checked below.
        foreach ($entries as $index => $entry) {
            if (!is_int($index) || !is_array($entry)) {
                throw new InvalidArgumentException(
                    "dapr.actors: entry \"{$index}\" is not a ['class' => ..., 'type' => ...] list entry. "
                    . 'A type => class map is no longer accepted.',
                );
            }

            $path = "dapr.actors[{$index}]";
            $class = ConfigValue::requiredString($entry, 'class', $path);
            if (!class_exists($class) && !interface_exists($class)) {
                throw new InvalidArgumentException("{$path}.class: class {$class} does not exist");
            }

            // basename() reads the short class name after the last separator
            $type = ConfigValue::optionalString($entry, 'type', $path) ?? basename(str_replace('\\', '/', $class));
            if (array_key_exists($type, $actors)) {
                throw new InvalidArgumentException(
                    "dapr.actors: type \"{$type}\" is configured for more than one class",
                );
            }

            $actors[$type] = $class;
        }

        return $actors;
    }

    /**
     * Integer seconds (also as the digit string an `env()` call returns) or an ISO 8601 duration, like the Symfony
     * bundle; months and years have no fixed length and Dapr cannot take them.
     *
     * @param string $key `idle_timeout`, `scan_interval` or `drain_timeout`
     *
     * @throws InvalidArgumentException when the value is neither
     */
    public function interval(string $key): ?DateInterval
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is parsed below.
        $value = $this->actorsConfig()[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return (
            self::parseInterval($value) ?? throw new InvalidArgumentException(
                "dapr.actors_config.{$key} must be a positive number of seconds or an ISO 8601 duration without months or years",
            )
        );
    }

    /**
     * @throws InvalidArgumentException when the block is malformed, or still uses the former `reentrant_config` key
     */
    public function reentrantConfig(): ?ReentrantConfig
    {
        $actorsConfig = $this->actorsConfig();
        if (($actorsConfig['reentrant_config'] ?? null) !== null) {
            throw new InvalidArgumentException(
                'dapr.actors_config.reentrant_config was renamed to dapr.actors_config.reentrancy '
                . "(['enabled' => bool, 'max_stack_depth' => ?int])",
            );
        }

        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $reentrancy = $actorsConfig['reentrancy'] ?? null;
        if ($reentrancy === null) {
            return null;
        }

        if (!is_array($reentrancy)) {
            throw new InvalidArgumentException(
                "dapr.actors_config.reentrancy must be ['enabled' => bool, 'max_stack_depth' => ?int]",
            );
        }

        if (($reentrancy['enabled'] ?? false) !== true) {
            return null;
        }

        $depth = ConfigValue::optionalInt($reentrancy, 'max_stack_depth', 'dapr.actors_config.reentrancy');
        if ($depth !== null && $depth < 1) {
            throw new InvalidArgumentException(
                'dapr.actors_config.reentrancy.max_stack_depth must be a positive integer',
            );
        }

        return new ReentrantConfig($depth);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function actorsConfig(): array
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $actorsConfig = $this->config['actors_config'] ?? [];

        return is_array($actorsConfig)
            ? $actorsConfig
            : throw new InvalidArgumentException('dapr.actors_config must be an array');
    }

    private static function parseInterval(mixed $value): ?DateInterval
    {
        // @mago-expect analysis:mixed-assignment — the input may be an untyped Laravel config value; it is narrowed below.
        $seconds = is_string($value) && ctype_digit($value) ? (int) $value : $value;
        if (is_int($seconds)) {
            return $seconds > 0 ? new DateInterval("PT{$seconds}S") : null;
        }

        return is_string($value) ? self::parseDuration($value) : null;
    }

    private static function parseDuration(string $duration): ?DateInterval
    {
        try {
            $interval = new DateInterval($duration);
        } catch (Exception) {
            return null;
        }

        return $interval->y || $interval->m ? null : $interval;
    }
}
