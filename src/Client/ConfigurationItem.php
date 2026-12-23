<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class ConfigurationItem
{
    public function __construct(
        public string $value,
        public string $version,
        public array $metadata = [],
    ) {}

    /**
     * @param array<array-key, mixed> $items the sidecar's `{key: {value, version, metadata}}` object
     *
     * @return array<string, self>
     */
    public static function listFromArray(array $items): array
    {
        $list = [];
        // @mago-expect analysis:mixed-assignment — decoded JSON; each item is checked before use
        foreach ($items as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $list[(string) $key] = new self(
                value: is_string($item['value'] ?? null) ? $item['value'] : '',
                version: is_scalar($item['version'] ?? null) ? (string) $item['version'] : '',
                metadata: is_array($item['metadata'] ?? null) ? $item['metadata'] : [],
            );
        }

        return $list;
    }
}
