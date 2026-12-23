<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Throwable;

/**
 * Thrown when the deprecated `ConfigurationHandler::subscribe()` receives a finite JSON registration instead of an SSE
 * stream, which is Dapr 1.19's HTTP behavior. Because the sidecar delivers updates to `/configuration/{store}/{key}`
 * rather than over the stream, the SDK unsubscribes the registration and directs callers to `register()` with a
 * mounted `Dapr\AppCallback\ConfigurationReceiver`.
 *
 * {@see $cleanedUp} indicates whether the sidecar confirmed unsubscription. When `false` and {@see $subscriptionId}
 * is known, either the unsubscribe failed (exposed via `getPrevious()`) or the response did not confirm removal (such
 * as `{"ok":false}`); retry `unsubscribe()` with that ID. Without an ID, the registration persists until sidecar restart.
 *
 * {@see getStatusCode()} and {@see getResponseBody()} reflect the registration response regardless of cleanup outcome.
 */
final class ConfigurationStreamUnsupported extends DaprException
{
    // @mago-expect lint:excessive-parameter-list — carries registration context alongside cleanup outcome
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
