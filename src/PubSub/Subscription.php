<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Attribute;
use Dapr\AppCallback\TopicHandler;
use Dapr\Helpers\MetadataValue;
use InvalidArgumentException;
use JsonSerializable;
use ReflectionClass;

/**
 * A topic the app receives. Pass it to `DaprAppBuilder::topic()`, or write it as an attribute on a
 * {@see \Dapr\AppCallback\TopicHandler} class, once per topic: `#[Subscription('pubsub', 'orders')]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class Subscription implements JsonSerializable
{
    /** @var array<string, string> */
    public array $metadata;

    /** Where the sidecar delivers events; {@see self::defaultRoute()} when the constructor gets none. */
    public string $route;

    /**
     * @param string|null $route delivery path; defaults to `/dapr/pubsub/{pubsubname}/{topic}` with both names
     *                           `rawurlencode`d
     * @param array<string, string|int|bool> $metadata sent to the sidecar as text, so `true` arrives as `'true'`
     * @param list<RoutingRule> $rules routes for the events that match a rule, tried in order; `$route` receives the
     *                                 rest. The subscription's handler serves every path.
     */
    // @mago-expect lint:excessive-parameter-list — the discovery document's fields; the optional ones trail so positional calls keep working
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
     * The subscriptions a handler class declares with this attribute.
     *
     * @return non-empty-list<self>
     *
     * @internal use {@see \Dapr\AppCallback\DaprAppBuilder::subscriber()}
     *
     * @throws InvalidArgumentException when the class does not exist, is no topic handler or declares none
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
            : throw new InvalidArgumentException("{$class} declares no topic: add #[Subscription('pubsub', 'topic')]");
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
