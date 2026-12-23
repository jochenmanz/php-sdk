<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Attribute;
use Dapr\Helpers\Internal\MetadataValue;
use JsonSerializable;

/**
 * Declares a pub/sub topic subscription. Pass it to `DaprAppBuilder::topic()`, or attach it as an attribute on a
 * {@see \Dapr\AppCallback\TopicHandler} class (repeatable): `#[Subscription('pubsub', 'orders')]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Subscription implements JsonSerializable
{
    /** @var array<string, string> */
    public array $metadata;

    /** Delivery path; defaults to {@see self::defaultRoute()} when omitted. */
    public string $route;

    /**
     * @param string|null $route delivery path; defaults to `/dapr/pubsub/{pubsubName}/{topic}` with both names
     *                           percent-encoded via `rawurlencode()`
     * @param array<string, string|int|bool> $metadata serialized as strings for the sidecar (`true` becomes `'true'`)
     * @param list<RoutingRule> $rules content-based routing rules evaluated in order; unmatched events fall through to
     *                                 `$route`. The same callback handler serves every path.
     */
    // @mago-expect lint:excessive-parameter-list — mirrors discovery document fields; optional params trail for positional compatibility
    public function __construct(
        public string $pubsubName,
        public string $topic,
        ?string $route = null,
        array $metadata = [],
        public ?string $deadLetterTopic = null,
        public ?BulkSubscribe $bulkSubscribe = null,
        public array $rules = [],
    ) {
        $this->metadata = array_map(MetadataValue::toString(...), $metadata);
        $this->route = $route ?? self::defaultRoute($pubsubName, $topic);
    }

    private static function defaultRoute(string $pubsubName, string $topic): string
    {
        return '/dapr/pubsub/' . rawurlencode($pubsubName) . '/' . rawurlencode($topic);
    }

    /**
     * @return array{
     *     pubsubname: string,
     *     topic: string,
     *     route?: string,
     *     routes?: array{rules: list<RoutingRule>, default: string},
     *     metadata?: array<string, string>,
     *     deadLetterTopic?: string,
     *     bulkSubscribe?: BulkSubscribe,
     * }
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $json = ['pubsubname' => $this->pubsubName, 'topic' => $this->topic];
        $json += $this->rules === []
            ? ['route' => $this->route]
            : ['routes' => ['rules' => $this->rules, 'default' => $this->route]];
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
