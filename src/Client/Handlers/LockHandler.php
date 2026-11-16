<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Client\UnlockStatus;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class LockHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function lock(string $storeName, string $resourceId, string $lockOwner, int $expiryInSeconds): bool
    {
        return $this->lockAsync($storeName, $resourceId, $lockOwner, $expiryInSeconds)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function lockAsync(
        string $storeName,
        string $resourceId,
        string $lockOwner,
        int $expiryInSeconds,
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request('POST', '/v1.0-alpha1/lock/' . rawurlencode($storeName), [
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

    /**
     * Releases a lock this owner holds; check the result: only {@see UnlockStatus::Success} released it.
     */
    public function unlock(string $storeName, string $resourceId, string $lockOwner): UnlockStatus
    {
        return $this->unlockAsync($storeName, $resourceId, $lockOwner)->wait(true);
    }

    /**
     * @return PromiseInterface<UnlockStatus>
     */
    public function unlockAsync(string $storeName, string $resourceId, string $lockOwner): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', '/v1.0-alpha1/unlock/' . rawurlencode($storeName), [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                ]),
            ]),
            static fn(ResponseInterface $response): UnlockStatus => UnlockStatus::fromSidecar(
                JsonHelper::decode($response->getBody()->getContents())['status'] ?? null,
            ),
        );
    }
}
