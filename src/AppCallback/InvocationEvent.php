<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * One call another app made to this app through service invocation.
 */
final readonly class InvocationEvent
{
    /**
     * @param string $method the invoked method's name, as registered
     * @param string $httpMethod the HTTP method the caller used
     * @param mixed $data the body decoded from JSON, or the body as a string when it is not JSON
     * @param string $body the body exactly as the sidecar sent it
     * @param array<string, string> $headers the request headers (multiple values joined with `, `, never the sidecar's
     *                                       API token)
     * @param array<array-key, mixed> $query the query parameters
     * @param array<string, string> $parameters the values of the route's `{placeholders}`, percent-decoded: `orders/{id}`
     *                                          called as `orders/17` gives `['id' => '17']`
     */
    // @mago-expect lint:excessive-parameter-list — the parts of the incoming request
    public function __construct(
        public string $method,
        public string $httpMethod,
        public mixed $data,
        public string $body,
        public ?string $contentType,
        public array $headers = [],
        public array $query = [],
        public array $parameters = [],
    ) {}
}
