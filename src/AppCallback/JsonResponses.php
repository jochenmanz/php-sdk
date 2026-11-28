<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the handler's responses, including the JSON error body shared by every callback.
 *
 * @internal
 */
final readonly class JsonResponses
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    public function empty(int $status = 200): ResponseInterface
    {
        return $this->responseFactory->createResponse($status);
    }

    public function json(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->encodedJson(JsonHelper::encode($data), $status);
    }

    private function encodedJson(string $json, int $status): ResponseInterface
    {
        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream($json));
    }

    /**
     * @param array<string, string> $headers
     */
    public function error(int $status, string $errorCode, string $message, array $headers = []): ResponseInterface
    {
        $json = json_encode(
            ['errorCode' => $errorCode, 'message' => $message],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $response = $this->encodedJson($json, $status);
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
