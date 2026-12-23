<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads the app's response to a delivery as the sidecar does.
 *
 * @internal
 */
final class Acknowledgment
{
    private function __construct() {}

    /**
     * No status means success, 404 drops the event, and any other error retries it.
     */
    public static function of(ResponseInterface $response): DeliveryStatus
    {
        $code = $response->getStatusCode();
        if ($code < 200 || $code >= 300) {
            return $code === 404 ? DeliveryStatus::DROP : DeliveryStatus::RETRY;
        }
        $body = (string) $response->getBody();
        // @mago-expect analysis:mixed-assignment — the app's JSON; checked below
        $result = json_validate($body) ? JsonHelper::decode($body) : null;
        if (!is_array($result)) {
            return DeliveryStatus::SUCCESS;
        }
        // Bulk routes report one status per event.
        // @mago-expect analysis:mixed-assignment — the app's JSON; checked below
        $status = $result['statuses'][0]['status'] ?? $result['status'] ?? '';

        return match (true) {
            $status === '' => DeliveryStatus::SUCCESS,
            is_string($status) => DeliveryStatus::tryFrom($status) ?? DeliveryStatus::RETRY,
            default => DeliveryStatus::RETRY,
        };
    }
}
