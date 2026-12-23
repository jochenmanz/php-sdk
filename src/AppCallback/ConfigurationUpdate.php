<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Client\ConfigurationItem;

/**
 * One configuration change delivered by the sidecar to a {@see ConfigurationReceiver} or a
 * {@see \Dapr\Configuration\ConfigurationWorker}. Dapr 1.19 sends one update per
 * changed key, in no guaranteed order, and each subscription covering the key receives its own update.
 *
 * Keys are read from the payload, never from the request path, which cannot preserve every key verbatim.
 */
final readonly class ConfigurationUpdate
{
    /**
     * @param array<string, ConfigurationItem> $items the current value of each changed key; an empty string is a value. PHP
     *                                                turns a key such as `"7"` into an integer.
     * @param list<string> $deletedKeys the keys the store reported as deleted (the Redis store sends an empty item)
     */
    public function __construct(
        public string $storeName,
        public string $subscriptionId,
        public array $items,
        public array $deletedKeys,
    ) {}
}
