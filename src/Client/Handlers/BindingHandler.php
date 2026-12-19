<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataValue;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class BindingHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @throws DaprException
     */
    public function send(
        \Dapr\Client\BindingRequest $bindingRequest,
        string $dataType = 'array',
    ): \Dapr\Client\BindingResponse {
        $response = Await::on($this->sendRequest($bindingRequest), $this->transport);
        $body = $response->getBody()->getContents();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        // After the wait, in the calling task: the hydration is the caller's code and may read the task's context.
        // A binding that answers nothing (204, or an empty 200) returns no data; one that answers something other than
        // JSON (a file, plain text) returns it as is.
        return new \Dapr\Client\BindingResponse(
            $bindingRequest,
            match (true) {
                $body === '' => null,
                $contentType !== '' && !str_contains($contentType, 'json') => $body,
                default => Hydrator::hydrate($dataType, ResponseJson::parse($response, $body, 'a JSON value')),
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
                    // The sidecar reads metadata as a string map: an empty one is `{}`, never `[]`
                    'metadata' => MetadataValue::map($bindingRequest->metadata),
                    'operation' => $bindingRequest->operation,
                ]),
            ],
        );
    }
}
