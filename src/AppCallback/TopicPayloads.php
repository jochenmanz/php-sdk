<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\PubSub\CloudEvent;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Builds the pieces of a {@see TopicEvent} from what the sidecar sends.
 *
 * @internal
 */
final class TopicPayloads
{
    /**
     * @return array<string, string> the request headers with multiple values joined, without the sidecar's API token
     */
    public static function headers(ServerRequestInterface $request): array
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            if (strcasecmp((string) $name, 'dapr-api-token') === 0) {
                continue;
            }

            $headers[(string) $name] = implode(', ', $values);
        }

        return $headers;
    }

    /**
     * The CloudEvent a bulk entry stands for. The subscription's `rawPayload` metadata decides how `event` reads,
     * never the payload itself.
     *
     * - Raw subscription: Dapr puts the payload bytes, base64-encoded, into `event` and the publisher's content type
     *   into `contentType` (`application/octet-stream` when unset). The bytes are decoded into the data of a
     *   synthetic CloudEvent (`source` `dapr`, `id` the entry ID) exactly as the `data_base64` of a single raw
     *   delivery is, and are never inspected: business JSON that holds `specversion` stays a payload.
     * - Otherwise: `event` is the CloudEvent object.
     *
     * @throws InvalidArgumentException when a raw `event` is not a valid base64 string, or another `event` is not a
     *                                  valid CloudEvent object
     */
    public static function entryEvent(Subscription $subscription, BulkEntry $entry): CloudEvent
    {
        if (!self::isRawPayload($subscription)) {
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
            'pubsubname' => $subscription->pubsubname,
            'topic' => $subscription->topic,
            'data_base64' => $entry->event,
        ]);
    }

    /**
     * Whether the subscription asks the sidecar for raw payloads. Dapr reads the exact `rawPayload` key and parses its
     * value as a Go boolean (`strconv.ParseBool`): a different key case or an unparseable value is not raw.
     */
    private static function isRawPayload(Subscription $subscription): bool
    {
        return in_array($subscription->metadata['rawPayload'] ?? '', ['1', 't', 'T', 'true', 'True', 'TRUE'], true);
    }
}
