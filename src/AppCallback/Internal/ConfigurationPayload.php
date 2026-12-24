<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\ConfigurationItem;
use Dapr\Exceptions\Internal\MalformedRequest;
use stdClass;

/**
 * Decodes the body of a configuration callback, `{"id": "...", "items": {"<key>": {"value", "version", "metadata"}}}`.
 * JSON objects stay `stdClass` so an empty object marking a deletion is distinguishable from an empty list.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — the sidecar's payload is validated field by field at the app boundary
final class ConfigurationPayload
{
    /**
     * @throws MalformedRequest when the body does not match the expected structure
     */
    public static function update(string $storeName, string $body): ConfigurationUpdate
    {
        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON; its shape is checked below
            $payload = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedRequest('Configuration update is not valid JSON', previous: $exception);
        }

        if (!$payload instanceof stdClass) {
            throw new MalformedRequest('Configuration update must be a JSON object');
        }
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked on the next line
        $id = $payload->id ?? null;
        if (!is_string($id) || $id === '') {
            throw new MalformedRequest('Configuration update needs a subscription "id"');
        }
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked on the next line
        $items = $payload->items ?? null;
        if (!$items instanceof stdClass) {
            throw new MalformedRequest('Configuration update needs an "items" object');
        }

        $current = [];
        $deleted = [];
        // @mago-expect analysis:mixed-assignment — decoded JSON; each item is checked before use
        foreach (get_object_vars($items) as $key => $item) {
            $key = (string) $key;
            if (!$item instanceof stdClass) {
                throw new MalformedRequest("Configuration item '{$key}' must be a JSON object");
            }

            // Redis sends an empty object for a deleted key; an empty string value is still a present key.
            if (get_object_vars($item) === []) {
                $deleted[] = $key;
                continue;
            }

            $current[$key] = self::item($key, $item);
        }

        return new ConfigurationUpdate($storeName, $id, $current, $deleted);
    }

    /**
     * Dapr omits empty fields, so only an omitted field defaults; an explicit `null` is malformed.
     *
     * @throws MalformedRequest
     */
    private static function item(string $key, stdClass $item): ConfigurationItem
    {
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked below
        $value = property_exists($item, 'value') ? $item->value : '';
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked below
        $version = property_exists($item, 'version') ? $item->version : '';
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked below
        $metadata = property_exists($item, 'metadata') ? $item->metadata : new stdClass();
        if (!is_string($value) || !is_string($version) || !$metadata instanceof stdClass) {
            throw new MalformedRequest(
                "Configuration item '{$key}' needs a string value and version and an object of metadata",
            );
        }

        return new ConfigurationItem($value, $version, get_object_vars($metadata));
    }
}
