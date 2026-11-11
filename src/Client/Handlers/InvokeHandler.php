<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\exceptions\DaprException;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class InvokeHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    /**
     * @throws DaprException
     * @param array<string, string|non-empty-array<array-key, string>> $metadata
     */
    public function invokeMethod(
        string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
    ): \Psr\Http\Message\ResponseInterface {
        return $this->responseFromPromise($this->promiseHandler
            ->handle($this->invokeMethodAsync($httpMethod, $appId, $methodName, $data, $metadata))
            ->wait());
    }

    /**
     * @param array<string, string|non-empty-array<array-key, string>> $metadata
     */
    public function invokeMethodAsync(
        string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
    ): PromiseInterface {
        $options = [];
        if ($data !== null && $data !== '' && $data !== false) {
            $options['body'] = JsonHelper::encode($data);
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

    private function responseFromPromise(mixed $response): ResponseInterface
    {
        if (!$response instanceof ResponseInterface) {
            throw new \UnexpectedValueException('Invocation promise did not resolve to an HTTP response.');
        }

        return $response;
    }
}
