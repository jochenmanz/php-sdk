<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Deserialization\IDeserializer;
use Dapr\exceptions\DaprException;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;

class InvokeHandler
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
    public function invokeMethod(
        string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
    ): \Psr\Http\Message\ResponseInterface {
        return $this->promiseHandler->handle($this->invokeMethodAsync(
            $httpMethod,
            $appId,
            $methodName,
            $data,
            $metadata,
        ))->wait();
    }

    public function invokeMethodAsync(
        string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
    ): PromiseInterface {
        $options = [];
        if ($data !== null && $data !== '' && $data !== false) {
            $options['body'] = $this->serializer->asJson($data);
        }
        $options['headers'] = $metadata;
        $appId = rawurlencode($appId->getAddress());
        $methodName = rawurlencode($methodName);
        $methodName = str_replace('%2F', '/', $methodName);
        return $this->promiseHandler->handle($this->httpClient->requestAsync(
            $httpMethod,
            "/v1.0/invoke/{$appId}/method/{$methodName}",
            $options,
        ));
    }
}
