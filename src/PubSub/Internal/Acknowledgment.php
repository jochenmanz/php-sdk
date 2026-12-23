<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\Helpers\Internal\JsonHelper;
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
        $result = self::object((string) $response->getBody());
        // Bulk routes report one status per event.
        // @mago-expect analysis:mixed-assignment — the app's JSON; checked below
        $entry = $result['statuses'][0] ?? $result;
        // @mago-expect analysis:mixed-assignment — the app's JSON; checked below
        $status = is_array($entry) ? self::lowerKeys($entry)['status'] ?? '' : '';

        return match (true) {
            $status === '' => DeliveryStatus::SUCCESS,
            is_string($status) => DeliveryStatus::tryFrom($status) ?? DeliveryStatus::RETRY,
            default => DeliveryStatus::RETRY,
        };
    }

    /**
     * Reads the JSON object that a body starts with, as the sidecar does. A PHP warning may follow it.
     *
     * @return array<array-key, mixed> empty when there is none; keys in lower case, because the sidecar accepts any
     */
    private static function object(string $body): array
    {
        $body = ltrim($body);
        $end = str_starts_with($body, '{') ? 0 : false;
        while ($end !== false) {
            $end = strpos($body, '}', $end);
            if ($end === false) {
                return [];
            }
            $end++;
            $json = substr($body, 0, $end);
            if (json_validate($json)) {
                /** @var array<array-key, mixed> $object */
                $object = JsonHelper::decode($json);

                return self::lowerKeys($object);
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @return array<array-key, mixed>
     */
    private static function lowerKeys(array $object): array
    {
        return array_combine(array_map(static fn(int|string $key): string => strtolower(
            (string) $key,
        ), array_keys($object)), $object);
    }
}
