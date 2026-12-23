<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\AppCallback\Internal\PayloadType;
use Dapr\Exceptions\Http\MalformedPayload;

final readonly class BindingEvent
{
    /**
     * @param mixed $data the body decoded from JSON, or the body as a string when it is not JSON (an empty body is the
     *                    empty string)
     * @param string|null $contentType the request's `Content-Type`. The sidecar always sends `application/json`,
     *                                 whatever the component's data is.
     * @param array<string, string> $metadata the request headers, which carry the component's event metadata
     *                                        (multiple values joined with `, `, never the sidecar's API token)
     */
    public function __construct(
        public string $name,
        public mixed $data,
        public string $body,
        public ?string $contentType,
        public array $metadata = [],
    ) {}

    /**
     * Hydrates the event data into an instance of `$type`, matching the `$as` parameter of client read methods.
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
