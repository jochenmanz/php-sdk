<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * One event delivered to an input binding handler.
 */
final readonly class BindingEvent
{
    /**
     * @param string $name the binding component's name
     * @param mixed $data the body decoded from JSON, or the body as a string when it is not JSON (an empty body is the
     *                    empty string)
     * @param string $body the body exactly as the sidecar sent it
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
}
