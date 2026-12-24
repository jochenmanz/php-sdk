<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\PubSub\CloudEvent;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;

/**
 * @internal
 */
final class TopicPayloads
{
    /**
     * Resolves a bulk entry into a CloudEvent. Interpretation is driven strictly by the subscription's `rawPayload`
     * metadata, never by inspecting the payload.
     *
     * - Raw subscription: Dapr places base64-encoded payload bytes in `event` and the content type in `contentType`
     *   (defaulting to `application/octet-stream`). Bytes are decoded into a synthetic CloudEvent (`source: dapr`,
     *   `id`: entry ID) without inspecting content, so JSON containing `specversion` remains a raw payload.
     * - Otherwise: `event` is treated as the CloudEvent object.
     *
     * @throws InvalidArgumentException when a raw `event` is invalid base64 or a non-raw `event` is not a valid CloudEvent
     */
    public static function entryEvent(Subscription $subscription, BulkEntry $entry): CloudEvent
    {
        if (!self::isRaw($subscription->metadata)) {
            return CloudEvent::fromArray(
                is_array($entry->event)
                    ? $entry->event
                    : throw new InvalidArgumentException('Bulk entry event is not a CloudEvent object'),
            );
        }

        return CloudEvent::fromArray([
            'specversion' => '1.0',
            'id' => $entry->entryId,
            'source' => 'dapr',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => $entry->contentType ?? 'application/octet-stream',
            'pubsubname' => $subscription->pubsubName,
            'topic' => $subscription->topic,
            'data_base64' => $entry->event,
        ]);
    }

    /**
     * Returns whether the subscription requests raw payloads. Dapr parses the exact `rawPayload` key with Go's
     * `strconv.ParseBool`, so different casing or unparseable values evaluate to `false`.
     *
     * @param array<string, string> $metadata of the subscription
     */
    public static function isRaw(array $metadata): bool
    {
        return in_array($metadata['rawPayload'] ?? '', ['1', 't', 'T', 'true', 'True', 'TRUE'], true);
    }
}
