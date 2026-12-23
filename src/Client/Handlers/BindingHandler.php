<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataValue;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class BindingHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function send(
        \Dapr\Client\BindingRequest $bindingRequest,
        string $dataType = 'array',
    ): \Dapr\Client\BindingResponse {
        $response = Await::on($this->sendRequest($bindingRequest), $this->transport);
        $body = $response->getBody()->getContents();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        // Hydrate after awaiting so user code runs in the calling task and sees its context.
        // Empty responses (204 or empty 200) yield null; non-JSON payloads are returned verbatim.
        return new \Dapr\Client\BindingResponse(
            $bindingRequest,
            match (true) {
                $body === '' => null,
                $contentType !== '' && !str_contains($contentType, 'json') => $body,
                default => self::decoded($body, $dataType),
            },
            $response->getHeaders(),
        );
    }

    /**
     * @return PromiseInterface<ResponseInterface>
     */
    private function sendRequest(\Dapr\Client\BindingRequest $bindingRequest): PromiseInterface
    {
        return $this->transport->request(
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
    }

    /**
     * Binding responses depend on the backing component, and the sidecar may label plain text as JSON; return
     * non-JSON bodies verbatim.
     */
    private static function decoded(string $body, string $dataType): mixed
    {
        try {
            // @mago-expect analysis:mixed-assignment — the binding's answer; hydrated next
            $value = JsonHelper::decode($body);
        } catch (\JsonException) {
            return $body;
        }

        return Hydrator::hydrate($dataType, $value);
    }
}
