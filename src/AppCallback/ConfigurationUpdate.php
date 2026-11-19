<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Client\ConfigurationItem;

/**
 * One configuration change the sidecar delivered to a {@see ConfigurationReceiver}. Dapr 1.19 sends one update per
 * changed key, in no guaranteed order, and each subscription that covers the key gets its own update.
 *
 * The keys come from the payload, never from the request path, which cannot carry every key faithfully.
 */
final readonly class ConfigurationUpdate
{
    /**
     * @param string $subscriptionId the ID {@see \Dapr\Client\Handlers\ConfigurationHandler::register()} returned
     * @param array<string, ConfigurationItem> $items the current value of each changed key; an empty string is a value
     * @param list<string> $deletedKeys the keys the store reported as deleted (the Redis store sends an empty item)
     */
    public function __construct(
        public string $storeName,
        public string $subscriptionId,
        public array $items,
        public array $deletedKeys,
    ) {}
}
