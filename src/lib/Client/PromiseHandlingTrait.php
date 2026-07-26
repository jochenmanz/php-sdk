<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\exceptions\DaprException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Trait PromiseHandlingTrait
 * @package Dapr\Client
 */
trait PromiseHandlingTrait
{
    private function handlePromise(
        PromiseInterface $closure,
        callable|null $transformResult = null,
        callable|null $errorTransformer = null,
    ): PromiseInterface {
        if ($transformResult === null) {
            $transformResult =
                fn(ResponseInterface|DaprException $response): \Psr\Http\Message\ResponseInterface => $response
                instanceof DaprException
                    ? throw $response
                    : $response;
        }
        if ($errorTransformer === null) {
            $errorTransformer =
                /**
                 * @return never
                 */
                fn(\Throwable $exception): never => match ($exception::class) {
                    ServerException::class, ClientException::class => throw new DaprException(
                        $exception->getResponse()->getBody()->getContents(),
                        $exception->getResponse()->getStatusCode(),
                        $exception,
                    ),
                    default => throw $exception,
                };
        }
        return $closure->then($transformResult, $errorTransformer);
    }
}
