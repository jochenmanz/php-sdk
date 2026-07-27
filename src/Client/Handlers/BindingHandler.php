<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\exceptions\DaprException;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class BindingHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    /**
     * @throws DaprException
     */
    public function invokeBinding(\Dapr\Client\BindingRequest $bindingRequest, string $dataType = 'array'): \Dapr\Client\BindingResponse
    {
        return $this->invokeBindingAsync($bindingRequest, $dataType)->wait();
    }

    public function invokeBindingAsync(\Dapr\Client\BindingRequest $bindingRequest, string $dataType = 'array'): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->putAsync('/v1.0/bindings/' . rawurlencode($bindingRequest->bindingName), [
                'body' => json_encode([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]),
            fn(ResponseInterface $response): \Dapr\Client\BindingResponse => new \Dapr\Client\BindingResponse(
                $bindingRequest,
                json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR),
                $response->getHeaders(),
            ),
        );
    }
}
