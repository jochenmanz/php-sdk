<?php

declare(strict_types=1);

namespace Dapr\Client;

use InvalidArgumentException;

/**
 * A configuration subscription the sidecar registered. The sidecar POSTs each change to the app until
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::unsubscribe()} ends it with this store and ID, or the sidecar
 * restarts. Keep the ID wherever the app can find it again to clean up.
 */
final readonly class ConfigurationSubscription
{
    /**
     * @param string $id the sidecar's opaque subscription ID; never empty
     *
     * @throws InvalidArgumentException for an empty store name or ID
     */
    public function __construct(
        public string $storeName,
        public string $id,
    ) {
        if ($storeName === '' || $id === '') {
            throw new InvalidArgumentException('A configuration subscription needs a store name and an ID');
        }
    }
}
