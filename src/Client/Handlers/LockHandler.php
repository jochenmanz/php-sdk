<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Client\UnlockStatus;
use Dapr\Concurrency\Await;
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
        return Await::on($this->lockRequest($storeName, $resourceId, $lockOwner, $expiryInSeconds), $this->transport);
    }

    /**
     * @return PromiseInterface<bool>
     */
    private function lockRequest(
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
        return Await::on($this->unlockRequest($storeName, $resourceId, $lockOwner), $this->transport);
    }

    /**
     * @return PromiseInterface<UnlockStatus>
     */
    private function unlockRequest(string $storeName, string $resourceId, string $lockOwner): PromiseInterface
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
