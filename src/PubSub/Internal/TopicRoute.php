<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Environment;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A subscription the app declares in its discovery response, and the route it receives the events on.
 *
 * @internal
 */
final readonly class TopicRoute
{
    /**
     * @param array<string, string> $metadata
     */
    // @mago-expect lint:excessive-parameter-list — the fields of a declared subscription
    public function __construct(
        public string $pubsub,
        public string $topic,
        public string $route,
        public array $metadata = [],
        public ?string $deadLetterTopic = null,
        public bool $isBulk = false,
    ) {}

    /**
     * Asks the app for its subscriptions, as the sidecar does.
     *
     * @return list<self>
     *
     * @throws DaprException when the app does not return its subscriptions
     * @throws InvalidArgumentException when a subscription cannot be streamed
     */
    public static function discover(RequestHandlerInterface $app): array
    {
        $response = $app->handle(self::request('GET', '/dapr/subscribe'));
        $body = (string) $response->getBody();
        if ($response->getStatusCode() !== 200 || !json_validate($body)) {
            throw new DaprException(
                "The app did not return its subscriptions (HTTP {$response->getStatusCode()} for /dapr/subscribe)",
                statusCode: $response->getStatusCode(),
            );
        }
        /** @var list<array{
         *     pubsubname: string,
         *     topic: string,
         *     route?: string,
         *     routes?: array{rules: list<mixed>, default: string},
         *     metadata?: array<string, string>,
         *     deadLetterTopic?: string,
         *     bulkSubscribe?: array{enabled: bool},
         * }> $subscriptions
         */
        $subscriptions = JsonHelper::decode($body);

        $routes = array_map(self::fromDeclaration(...), $subscriptions);
        foreach ($routes as $route) {
            if ($app instanceof DaprAppHandler && !$app->serves('POST', $route->route)) {
                throw new InvalidArgumentException(
                    "The subscription to {$route->pubsub}/{$route->topic} has no handler in this process. If a controller of "
                    . 'the app serves it, pass the events on to the web server (dispatchingTo() or --dispatch).',
                );
            }
        }

        return $routes;
    }

    /**
     * @param array{
     *     pubsubname: string,
     *     topic: string,
     *     route?: string,
     *     routes?: array{rules: list<mixed>, default: string},
     *     metadata?: array<string, string>,
     *     deadLetterTopic?: string,
     *     bulkSubscribe?: array{enabled: bool},
     * } $declaration
     */
    private static function fromDeclaration(array $declaration): self
    {
        if (($declaration['routes']['rules'] ?? []) !== []) {
            throw new InvalidArgumentException(
                "The subscription to {$declaration['pubsubname']}/{$declaration['topic']} has routing rules, which Dapr "
                . 'evaluates only when it delivers events over HTTP',
            );
        }

        return new self(
            $declaration['pubsubname'],
            $declaration['topic'],
            $declaration['route'] ?? $declaration['routes']['default'] ?? '/',
            $declaration['metadata'] ?? [],
            $declaration['deadLetterTopic'] ?? null,
            $declaration['bulkSubscribe']['enabled'] ?? false,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public static function request(string $method, string $path, array $headers = [], string $body = ''): ServerRequest
    {
        $token = Environment::get('APP_API_TOKEN');

        return new ServerRequest(
            $method,
            $path,
            [...$headers, ...($token === null ? [] : ['dapr-api-token' => $token])],
            $body,
        );
    }
}
