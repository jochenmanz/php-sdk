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
 * Trait HttpInvokeTrait
 * @package Dapr\Client
 */
trait HttpInvokeTrait
{
    use PromiseHandlingTrait;

    protected IDeserializer $deserializer;
    protected ISerializer $serializer;
    protected Client $httpClient;

    /**
     * @throws DaprException
     */
    public function invokeMethod(
        string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
    ): ResponseInterface {
        return $this->handlePromise($this->invokeMethodAsync(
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
        // @mago-expect lint:no-boolean-literal-comparison — sentinel value pattern
        if ($data !== null && $data !== '' && $data !== false) {
            $options['body'] = $this->serializer->asJson($data);
        }
        $options['headers'] = $metadata;
        $appId = rawurlencode($appId->getAddress());
        $methodName = rawurlencode($methodName);
        $methodName = str_replace('%2F', '/', $methodName);
        return $this->handlePromise($this->httpClient->requestAsync(
            $httpMethod,
            "/v1.0/invoke/{$appId}/method/{$methodName}",
            $options,
        ));
    }
}
