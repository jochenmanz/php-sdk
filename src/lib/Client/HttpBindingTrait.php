<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Deserialization\IDeserializer;
use Dapr\exceptions\DaprException;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Trait HttpBindingTrait
 * @package Dapr\Client
 */
trait HttpBindingTrait
{
    protected ISerializer $serializer;
    protected IDeserializer $deserializer;
    protected Client $httpClient;

    /**
     * @throws DaprException
     */
    public function invokeBinding(BindingRequest $bindingRequest, string $dataType = 'array'): BindingResponse
    {
        return $this->invokeBindingAsync($bindingRequest, $dataType)->wait();
    }

    public function invokeBindingAsync(BindingRequest $bindingRequest, string $dataType = 'array'): PromiseInterface
    {
        return $this->handlePromise(
            $this->httpClient->putAsync('/v1.0/bindings/' . rawurlencode($bindingRequest->bindingName), [
                'body' => $this->serializer->asJson([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ]),
            ]),
            fn(ResponseInterface $response): BindingResponse => new BindingResponse(
                $bindingRequest,
                $this->deserializer->fromJson($dataType, $response->getBody()->getContents()),
                $response->getHeaders(),
            ),
        );
    }
}
