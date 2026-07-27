<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Deserialization\IDeserializer;
use Dapr\exceptions\DaprException;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class BindingHandler
{
    public function __construct(
        private Client $httpClient,
        private ISerializer $serializer,
        private IDeserializer $deserializer,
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
                'body' => $this->serializer->asJson([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ]),
            ]),
            fn(ResponseInterface $response): \Dapr\Client\BindingResponse => new \Dapr\Client\BindingResponse(
                $bindingRequest,
                $this->deserializer->fromJson($dataType, $response->getBody()->getContents()),
                $response->getHeaders(),
            ),
        );
    }
}
