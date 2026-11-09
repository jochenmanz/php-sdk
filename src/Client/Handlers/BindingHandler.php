<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\exceptions\DaprException;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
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
                'body' => JsonHelper::encode([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ]),
            ]),
            function (ResponseInterface $response) use ($bindingRequest, $dataType): \Dapr\Client\BindingResponse {
                $data = JsonHelper::decode($response->getBody()->getContents());
                if ($dataType !== 'array' && is_array($data)) {
                    $data = Hydrator::hydrateFromArray($dataType, $data);
                }

                return new \Dapr\Client\BindingResponse(
                    $bindingRequest,
                    $data,
                    $response->getHeaders(),
                );
            },
        );
    }
}
