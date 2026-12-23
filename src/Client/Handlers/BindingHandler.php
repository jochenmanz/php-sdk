<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BindingRequest;
use Dapr\Client\BindingResponse;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataValue;

class BindingHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Invokes an output binding.
     *
     * @param string $as class name or primitive type that a JSON response is converted to
     */
    public function send(BindingRequest $bindingRequest, string $as = 'array'): BindingResponse
    {
        $response = Await::response(
            $this->transport,
            'PUT',
            '/v1.0/bindings/' . PathSegment::encode($bindingRequest->bindingName, 'bindingName'),
            [
                'body' => JsonHelper::encode([
                    'data' => $bindingRequest->data,
                    // Sidecar expects metadata as a string map; object cast ensures empty maps encode as `{}`.
                    'metadata' => MetadataValue::map($bindingRequest->metadata),
                    'operation' => $bindingRequest->operation,
                ]),
            ],
        );
        $body = $response->getBody()->getContents();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        // Empty responses (204 or empty 200) yield null; non-JSON payloads are returned verbatim.
        return new BindingResponse(
            $bindingRequest,
            match (true) {
                $body === '' => null,
                $contentType !== '' && !str_contains($contentType, 'json') => $body,
                default => self::decoded($body, $as),
            },
            $response->getHeaders(),
        );
    }

    /**
     * Binding responses depend on the backing component, and the sidecar may label plain text as JSON; return
     * non-JSON bodies verbatim.
     */
    private static function decoded(string $body, string $as): mixed
    {
        try {
            // @mago-expect analysis:mixed-assignment — the binding's answer; hydrated next
            $value = JsonHelper::decode($body);
        } catch (\JsonException) {
            return $body;
        }

        return Hydrator::hydrate($as, $value);
    }
}
