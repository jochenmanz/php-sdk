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
        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream(JsonHelper::encode($data)));
    }

    /**
     * @param array<string, string> $headers
     */
    public function error(int $status, string $errorCode, string $message, array $headers = []): ResponseInterface
    {
        $response = $this->json(['errorCode' => $errorCode, 'message' => $message], $status);
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
