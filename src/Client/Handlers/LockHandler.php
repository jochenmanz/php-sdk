<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class LockHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function tryLock(string $storeName, string $resourceId, string $lockOwner, int $expiryInSeconds): bool
    {
        return $this->tryLockAsync($storeName, $resourceId, $lockOwner, $expiryInSeconds)->wait(true);
    }

    public function tryLockAsync(
        string $storeName,
        string $resourceId,
        string $lockOwner,
        int $expiryInSeconds,
    ): PromiseInterface {
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync('/v1.0-alpha1/lock/' . rawurlencode($storeName), [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                    'expiryInSeconds' => $expiryInSeconds,
                ]),
            ]),
            static fn(ResponseInterface $response): bool => (
                JsonHelper::decode($response->getBody()->getContents())['success'] ?? false
            ),
        );
    }

    public function unlock(string $storeName, string $resourceId, string $lockOwner): string
    {
        return $this->unlockAsync($storeName, $resourceId, $lockOwner)->wait(true);
    }

    public function unlockAsync(string $storeName, string $resourceId, string $lockOwner): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync('/v1.0-alpha1/unlock/' . rawurlencode($storeName), [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                ]),
            ]),
            fn(ResponseInterface $response): string => $this->parseLockStatus(
                JsonHelper::decode($response->getBody()->getContents())['status'] ?? null,
            ),
        );
    }

    private function parseLockStatus(mixed $status): string
    {
        return match (true) {
            $status === 0 => 'SUCCESS',
            $status === 1 => 'LOCK_DOES_NOT_EXIST',
            $status === 2 => 'LOCK_BELONGS_TO_OTHERS',
            is_string($status) => $status,
            default => 'UNKNOWN',
        };
    }
}
