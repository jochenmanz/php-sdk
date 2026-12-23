<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\TransferException;

/**
 * Turns a Guzzle exception into the one that the SDK throws, so that none of Guzzle's reaches the caller.
 *
 * @internal
 */
final class TransportFailure
{
    private function __construct() {}

    /**
     * @param bool $certainlyNotSent whether no attempt can have reached the sidecar
     */
    public static function of(\Throwable $failure, bool $certainlyNotSent): \Throwable
    {
        return match (true) {
            $failure instanceof BadResponseException => DaprException::fromResponse($failure->getResponse(), $failure),
            // Partial response (e.g., body timed out): the sidecar was reached and may have acted, so do not throw SidecarUnavailable.
            $failure instanceof ResponseException => self::incomplete($failure),
            $failure instanceof ConnectException && $certainlyNotSent => new ConnectionFailed(
                self::unreachable($failure),
                previous: $failure,
            ),
            $failure instanceof TransferException => new SidecarUnavailable(
                self::unreachable($failure),
                previous: $failure,
            ),
            default => $failure,
        };
    }

    private static function unreachable(\Throwable $failure): string
    {
        return "The Dapr sidecar could not be reached: {$failure->getMessage()}";
    }

    /**
     * Translates a partial response failure (e.g., body timeout). The sidecar was reached and may have acted, so this
     * is not a retry-safe {@see SidecarUnavailable}.
     */
    private static function incomplete(ResponseException $failure): DaprException
    {
        $status = $failure->getResponse()->getStatusCode();

        return new DaprException(
            "The Dapr sidecar's answer did not complete: {$failure->getMessage()}",
            $status,
            $failure,
            statusCode: $status,
        );
    }
}
