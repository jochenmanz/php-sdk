<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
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
        return Await::on($this->sendRequest($bindingRequest, $dataType), $this->transport);
    }

    /**
     * @return PromiseInterface<\Dapr\Client\BindingResponse>
     */
    private function sendRequest(
        \Dapr\Client\BindingRequest $bindingRequest,
        string $dataType = 'array',
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request('PUT', '/v1.0/bindings/' . rawurlencode($bindingRequest->bindingName), [
                'body' => JsonHelper::encode([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ]),
            ]),
            static fn(ResponseInterface $response): \Dapr\Client\BindingResponse => new \Dapr\Client\BindingResponse(
                $bindingRequest,
                Hydrator::hydrate($dataType, JsonHelper::decode($response->getBody()->getContents())),
                $response->getHeaders(),
            ),
        );
    }
}
