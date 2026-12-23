<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\AppCallback\Internal\PayloadType;
use Dapr\Exceptions\Http\MalformedPayload;

final readonly class InvocationEvent
{
    /**
     * @param mixed $data the body decoded from JSON, or the body as a string when it is not JSON
     * @param array<string, string> $headers the request headers (multiple values joined with `, `, never the sidecar's
     *                                       API token)
     * @param array<array-key, mixed> $query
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

    /**
     * Hydrates the request body into an instance of `$type`, matching the `$as` parameter of client read methods.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws MalformedPayload when the payload does not fit the class
     */
    public function dataAs(string $type): object
    {
        return PayloadType::hydrate($type, $this->data);
    }
}
