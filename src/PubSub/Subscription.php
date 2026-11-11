<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use JsonSerializable;

/**
 * A topic subscription, serialised as an entry of the `/dapr/subscribe` discovery document.
 *
 * @codeCoverageIgnore via integration tests
 */
class Subscription implements JsonSerializable
{
    /** Where the sidecar delivers events; {@see self::defaultRoute()} when the constructor gets none. */
    public string $route;

    /**
     * @param string|null $route delivery path; defaults to `/dapr/pubsub/{pubsubname}/{topic}` with both names
     *                           `rawurlencode`d
     * @param array<string, string> $metadata component metadata, such as `rawPayload`
     */
    // @mago-expect lint:excessive-parameter-list — the discovery document's fields; the optional ones trail so positional calls keep working
    public function __construct(
        public string $pubsubname,
        public string $topic,
        ?string $route = null,
        public array $metadata = [],
        public ?string $deadLetterTopic = null,
        public ?BulkSubscribe $bulkSubscribe = null,
    ) {
        $this->route = $route ?? self::defaultRoute($pubsubname, $topic);
    }

    private static function defaultRoute(string $pubsubname, string $topic): string
    {
        return '/dapr/pubsub/' . rawurlencode($pubsubname) . '/' . rawurlencode($topic);
    }

    /**
     * @return array{
     *     pubsubname: string,
     *     topic: string,
     *     route: string,
     *     metadata?: array<string, string>,
     *     deadLetterTopic?: string,
     *     bulkSubscribe?: BulkSubscribe,
     * }
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $json = ['pubsubname' => $this->pubsubname, 'topic' => $this->topic, 'route' => $this->route];
        if ($this->metadata !== []) {
            $json['metadata'] = $this->metadata;
        }

        if ($this->deadLetterTopic !== null) {
            $json['deadLetterTopic'] = $this->deadLetterTopic;
        }

        if ($this->bulkSubscribe !== null) {
            $json['bulkSubscribe'] = $this->bulkSubscribe;
        }

        return $json;
    }
}
