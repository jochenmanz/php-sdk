<?php

declare(strict_types=1);

namespace Dapr\Client;

use InvalidArgumentException;

/**
 * Handle for a registered configuration subscription. The sidecar POSTs updates to the app until
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::unsubscribe()} is called with this store name and ID, or until
 * the sidecar restarts. Persist the ID if you need to unsubscribe later.
 */
final readonly class ConfigurationSubscription
{
    /**
     * @internal
     *
     * @param string $id opaque non-empty subscription ID assigned by the sidecar
     *
     * @throws InvalidArgumentException when `$storeName` or `$id` is empty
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
