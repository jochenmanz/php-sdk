<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;

/**
 * Reads the callback part of `config/dapr.php` (`subscriptions`, `bindings` and `jobs`), with the same semantics as
 * the Symfony bundle's configuration. An invalid entry fails with an {@see InvalidArgumentException} that names the
 * key, when the callback registry is first resolved.
 */
// @mago-expect lint:cyclomatic-complexity — one validator for the three callback blocks; splitting it would scatter the rules
// @mago-expect lint:kan-defect — the same branches: each block checks its entries, and the pragma is for the whole class
final readonly class CallbackSettingsReader
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function __construct(
        private array $config,
    ) {}

    /**
     * @return list<array{Subscription, string|null}> each subscription with the handler that serves its route, if any
     */
    public function subscriptions(): array
    {
        $subscriptions = [];
        foreach (ConfigValue::entriesOrNames(
            'subscriptions',
            $this->config['subscriptions'] ?? [],
        ) as $index => $entry) {
            if (is_string($entry)) {
                foreach (Subscription::declaredBy($entry) as $subscription) {
                    $subscriptions[] = [$subscription, $entry];
                }
                continue;
            }
            $path = "dapr.subscriptions[{$index}]";
            $subscriptions[] = [
                new Subscription(
                    pubsubname: ConfigValue::requiredString($entry, 'pubsub_name', $path),
                    topic: ConfigValue::requiredString($entry, 'topic', $path),
                    route: ConfigValue::optionalString($entry, 'route', $path),
                    metadata: self::metadata($entry['metadata'] ?? [], $path),
                    deadLetterTopic: ConfigValue::optionalString($entry, 'dead_letter_topic', $path),
                    bulkSubscribe: self::bulk($entry['bulk'] ?? null, $path),
                ),
                ConfigValue::optionalString($entry, 'handler', $path),
            ];
        }

        return $subscriptions;
    }

    /**
     * @return list<array{name: string, handler: string, route: string|null}>
     */
    public function bindings(): array
    {
        $bindings = [];
        foreach (ConfigValue::entries('bindings', $this->config['bindings'] ?? []) as $index => $entry) {
            $path = "dapr.bindings[{$index}]";
            $bindings[] = [
                'name' => ConfigValue::requiredString($entry, 'name', $path),
                'handler' => ConfigValue::requiredString($entry, 'handler', $path),
                'route' => ConfigValue::optionalString($entry, 'route', $path),
            ];
        }

        return $bindings;
    }

    /**
     * @return list<array{name: string, handler: string}> the name `'*'` is the catch-all
     */
    public function jobs(): array
    {
        $jobs = [];
        foreach (ConfigValue::entries('jobs', $this->config['jobs'] ?? []) as $index => $entry) {
            $path = "dapr.jobs[{$index}]";
            $jobs[] = [
                'name' => ConfigValue::requiredString($entry, 'name', $path),
                'handler' => ConfigValue::requiredString($entry, 'handler', $path),
            ];
        }

        return $jobs;
    }

    /**
     * `bulk` is a block, or `true` for the sidecar's defaults. A block enables bulk delivery unless it says
     * `'enabled' => false`, as in the Symfony bundle.
     */
    private static function bulk(mixed $bulk, string $path): ?BulkSubscribe
    {
        if ($bulk === null || $bulk === false) {
            return null;
        }

        if ($bulk === true) {
            return new BulkSubscribe();
        }

        if (!is_array($bulk)) {
            throw new InvalidArgumentException("{$path}.bulk must be an array or a boolean");
        }

        if (($bulk['enabled'] ?? true) !== true) {
            return null;
        }

        return new BulkSubscribe(
            enabled: true,
            maxMessagesCount: ConfigValue::optionalInt($bulk, 'max_messages_count', "{$path}.bulk"),
            maxAwaitDurationMs: ConfigValue::optionalInt($bulk, 'max_await_duration_ms', "{$path}.bulk"),
        );
    }

    /**
     * The sidecar reads component metadata as strings, so `rawPayload => true` has to arrive as `'true'`.
     *
     * @return array<string, string>
     */
    private static function metadata(mixed $metadata, string $path): array
    {
        if (!is_array($metadata)) {
            throw new InvalidArgumentException("{$path}.metadata must be an array");
        }

        $strings = [];
        // @mago-expect analysis:mixed-assignment — Laravel config metadata crosses an unvalidated config boundary; each value is checked below.
        foreach ($metadata as $name => $value) {
            $strings[(string) $name] = match (true) {
                is_bool($value), is_int($value), is_string($value) => \Dapr\Helpers\MetadataValue::toString($value),
                default => throw new InvalidArgumentException(
                    "{$path}.metadata.{$name} must be a string, integer or boolean",
                ),
            };
        }

        return $strings;
    }
}
