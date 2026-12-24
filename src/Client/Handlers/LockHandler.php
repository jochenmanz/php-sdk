<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\UnlockStatus;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\JsonHelper;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final class LockHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Tries once to acquire a lock.
     *
     * @param string $lockOwner identifies this holder; pass the same value to {@see unlock()}
     * @param int $expiryInSeconds after which the lock is released on its own
     *
     * @return bool `false` when another owner holds the lock
     */
    public function lock(string $storeName, string $resourceId, string $lockOwner, int $expiryInSeconds): bool
    {
        $response = Await::response(
            $this->transport,
            'POST',
            '/v1.0-alpha1/lock/' . PathSegment::encode($storeName, 'storeName'),
            [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                    'expiryInSeconds' => $expiryInSeconds,
                ]),
            ],
        );
        // Sidecar omits false success (protobuf zero value), so `{}` indicates lock contention.
        $answer = ResponseJson::decode(
            $response,
            'a JSON object with a boolean success',
            static fn(array $answer): bool => (
                (!array_is_list($answer) || $answer === [])
                && is_bool($answer['success'] ?? false)
            ),
        );

        return ($answer['success'] ?? false) === true;
    }

    /**
     * Releases a lock held by `$lockOwner`; only {@see UnlockStatus::Success} confirms release.
     */
    public function unlock(string $storeName, string $resourceId, string $lockOwner): UnlockStatus
    {
        $response = Await::response(
            $this->transport,
            'POST',
            '/v1.0-alpha1/unlock/' . PathSegment::encode($storeName, 'storeName'),
            [
                'body' => JsonHelper::encode([
                    'resourceId' => $resourceId,
                    'lockOwner' => $lockOwner,
                ]),
            ],
        );
        $answer = ResponseJson::decode(
            $response,
            'a JSON object with an unlock status',
            static fn(array $answer): bool => !array_is_list($answer) || $answer === [],
        );

        return UnlockStatus::fromSidecar($answer['status'] ?? null);
    }
}
