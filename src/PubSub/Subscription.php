<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Attribute;
use Dapr\AppCallback\TopicHandler;
use Dapr\Helpers\Internal\MetadataValue;
use InvalidArgumentException;
use JsonSerializable;
use ReflectionClass;

/**
 * Declares a pub/sub topic subscription. Pass it to `DaprAppBuilder::topic()`, or attach it as an attribute on a
 * {@see \Dapr\AppCallback\TopicHandler} class (repeatable): `#[Subscription('pubsub', 'orders')]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Subscription implements JsonSerializable
{
    /** @var array<string, string> */
    public array $metadata;

    /** Delivery path; defaults to {@see self::defaultRoute()} when omitted. */
    public string $route;

    /**
     * @param string|null $route delivery path; defaults to `/dapr/pubsub/{pubsubname}/{topic}` with both names
     *                           percent-encoded via `rawurlencode()`
     * @param array<string, string|int|bool> $metadata serialized as strings for the sidecar (`true` becomes `'true'`)
     * @param list<RoutingRule> $rules content-based routing rules evaluated in order; unmatched events fall through to
     *                                 `$route`. The same callback handler serves every path.
     */
    // @mago-expect lint:excessive-parameter-list — mirrors discovery document fields; optional params trail for positional compatibility
    public function __construct(
        public string $pubsubname,
        public string $topic,
        ?string $route = null,
        array $metadata = [],
        public ?string $deadLetterTopic = null,
        public ?BulkSubscribe $bulkSubscribe = null,
        public array $rules = [],
    ) {
        $this->metadata = array_map(MetadataValue::toString(...), $metadata);
        $this->route = $route ?? self::defaultRoute($pubsubname, $topic);
    }

    /**
     * Returns the subscriptions declared by `#[Subscription]` attributes on a handler class.
     *
     * @return non-empty-list<self>
     *
     * @internal use {@see \Dapr\AppCallback\DaprAppBuilder::subscriber()}
     *
     * @throws InvalidArgumentException when the class does not implement `TopicHandler` or declares no subscriptions
     */
    public static function declaredBy(string $class): array
    {
        if (!is_subclass_of($class, TopicHandler::class)) {
            throw new InvalidArgumentException("{$class} must be a class that implements " . TopicHandler::class);
        }

        $subscriptions = [];
        foreach (new ReflectionClass($class)->getAttributes(self::class) as $attribute) {
            $subscriptions[] = $attribute->newInstance();
        }

        return $subscriptions !== []
            ? $subscriptions
            : throw new InvalidArgumentException(
                "{$class} does not declare a topic: add #[Subscription('pubsub', 'topic')]",
            );
    }

    /**
     * @return non-empty-list<string>
     */
    public function paths(): array
    {
        $paths = [$this->route];
        foreach ($this->rules as $rule) {
            $paths[] = $rule->path;
        }

        return array_values(array_unique($paths));
    }

    private static function defaultRoute(string $pubsubname, string $topic): string
    {
        return '/dapr/pubsub/' . rawurlencode($pubsubname) . '/' . rawurlencode($topic);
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
        $json = ['pubsubname' => $this->pubsubname, 'topic' => $this->topic];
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
