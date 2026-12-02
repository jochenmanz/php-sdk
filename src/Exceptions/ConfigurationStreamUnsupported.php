<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Throwable;

/**
 * The deprecated `ConfigurationHandler::subscribe()` or `subscribeAsync()` got a finite JSON registration instead of a
 * Server-Sent Events stream, which is what Dapr 1.19 sends. The sidecar then delivers changes to the app's
 * `/configuration/{store}/{key}` route, never to the stream, so the SDK unsubscribes the registration it was told about
 * and fails with the migration path: `register()` plus a mounted `Dapr\AppCallback\ConfigurationReceiver`.
 *
 * {@see $cleanedUp} says whether the sidecar confirmed that the registration is gone. When it is false and
 * {@see $subscriptionId} is known, the unsubscribe either failed (the failure is the previous exception) or got an
 * answer that does not confirm, such as `{"ok":false}` (no previous exception); either way the caller can retry it with that
 * ID. Without an ID, the registration stays on the sidecar until it restarts.
 *
 * {@see getStatusCode()} and {@see getResponseBody()} are those of the registration response, whatever the cleanup got.
 */
final class ConfigurationStreamUnsupported extends DaprException
{
    // @mago-expect lint:excessive-parameter-list — the registration's context plus its cleanup outcome
    public function __construct(
        public readonly string $storeName,
        public readonly ?string $subscriptionId,
        public readonly bool $cleanedUp,
        string $responseBody,
        ?Throwable $cleanupFailure = null,
        int $registrationStatus = 200,
    ) {
        parent::__construct(
            self::describe($storeName, $subscriptionId, $cleanedUp, $cleanupFailure),
            $registrationStatus,
            $cleanupFailure,
            statusCode: $registrationStatus,
            responseBody: $responseBody,
        );
    }

    private static function describe(
        string $storeName,
        ?string $subscriptionId,
        bool $cleanedUp,
        ?Throwable $cleanupFailure,
    ): string {
        $migration =
            "The sidecar answered the configuration subscription of store '{$storeName}' with a finite JSON "
            . 'registration, not a stream: it delivers changes to the app instead. Use '
            . 'ConfigurationHandler::register() and mount Dapr\AppCallback\ConfigurationReceiver.';

        return match (true) {
            $cleanedUp => "{$migration} The registration '{$subscriptionId}' was unsubscribed.",
            $subscriptionId !== null => "{$migration} The sidecar did not confirm unsubscribing the registration. "
                . "To follow up, call unsubscribe('{$storeName}', '{$subscriptionId}')"
                . ($cleanupFailure === null ? '.' : ": {$cleanupFailure->getMessage()}"),
            default => "{$migration} The response carried no subscription ID, so the registration cannot be unsubscribed "
                . 'and stays until the sidecar restarts.',
        };
    }
}
