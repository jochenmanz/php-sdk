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
        // @mago-expect analysis:mixed-assignment — Guzzle wait() is untyped; the result is narrowed immediately below.
        $result = $this->tryLockAsync($storeName, $resourceId, $lockOwner, $expiryInSeconds)->wait(true);

        if (!is_bool($result)) {
            throw new \TypeError('Lock result must be a bool.');
        }

        return $result;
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
            static function (ResponseInterface $response): bool {
                // @mago-expect analysis:mixed-assignment — decoded JSON has no schema; validate the success field below.
                $success = JsonHelper::decode($response->getBody()->getContents())['success'] ?? false;

                if (!is_bool($success)) {
                    throw new \TypeError('Lock success status must be a bool.');
                }

                return $success;
            },
        );
    }

    public function unlock(string $storeName, string $resourceId, string $lockOwner): string
    {
        // @mago-expect analysis:mixed-assignment — Guzzle wait() is untyped; the result is narrowed immediately below.
        $result = $this->unlockAsync($storeName, $resourceId, $lockOwner)->wait(true);

        if (!is_string($result)) {
            throw new \TypeError('Unlock result must be a string.');
        }

        return $result;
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
