<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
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
            $this->transport->request('POST', '/v1.0-alpha1/lock/' . PathSegment::encode($storeName, 'storeName'), [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                    'expiryInSeconds' => $expiryInSeconds,
                ]),
            ]),
            static function (ResponseInterface $response): bool {
                // The sidecar omits a false success (a protobuf zero value), so `{}` is a refused lock
                $answer = ResponseJson::decode(
                    $response,
                    'a JSON object with a boolean success',
                    static fn(array $answer): bool => (
                        (!array_is_list($answer) || $answer === [])
                        && is_bool($answer['success'] ?? false)
                    ),
                );

                return ($answer['success'] ?? false) === true;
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
            $this->transport->request('POST', '/v1.0-alpha1/unlock/' . PathSegment::encode($storeName, 'storeName'), [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                ]),
            ]),
            static fn(ResponseInterface $response): UnlockStatus => UnlockStatus::fromSidecar(
                ResponseJson::decode(
                    $response,
                    'a JSON object with an unlock status',
                    static fn(array $answer): bool => !array_is_list($answer) || $answer === [],
                )['status'] ?? null,
            ),
        );
    }
}
