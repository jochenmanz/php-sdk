<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\Http\MalformedRequest;

/**
 * One entry of a bulk delivery envelope.
 *
 * @internal
 */
final readonly class BulkEntry
{
    /**
     * @param mixed $event a CloudEvent object, or the raw payload of a raw subscription
     * @param array<string, string> $metadata
     */
    public function __construct(
        public string $entryId,
        public mixed $event,
        public ?string $contentType,
        public array $metadata,
    ) {}

    /**
     * @param mixed $entry one decoded element of the envelope's `entries`
     *
     * @throws MalformedRequest when the entry has no `entryId`, so no status can be reported for it
     */
    public static function fromJson(mixed $entry): self
    {
        if (!is_array($entry)) {
            throw new MalformedRequest('Bulk delivery has an entry that is not an object');
        }

        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; it is checked below
        $entryId = $entry['entryId'] ?? null;
        if (!is_string($entryId) || $entryId === '') {
            throw new MalformedRequest('Bulk delivery has an entry without an entryId');
        }

        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; it is checked below
        $contentType = $entry['contentType'] ?? null;

        return new self(
            $entryId,
            $entry['event'] ?? null,
            is_string($contentType) ? $contentType : null,
            self::stringMap($entry['metadata'] ?? null),
        );
    }

    /**
     * @return array<string, string> the string entries of a decoded JSON object
     */
    private static function stringMap(mixed $value): array
    {
        $map = [];
        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; only strings are kept
        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (!is_string($item)) {
                continue;
            }

            $map[(string) $key] = $item;
        }

        return $map;
    }
}
