<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

/**
 * Proves to the app that a work item comes from its own worker.
 *
 * The app token alone does not: the sidecar adds it to every call it forwards, also to one that another app makes through
 * service invocation. So the worker signs the item with the token, which never leaves the app, its worker and the
 * sidecar.
 *
 * @internal
 */
final class WorkItemSignature
{
    public const string HEADER = 'dapr-work-item-signature';

    private function __construct() {}

    public static function of(string $workItem, #[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', "dapr-work-item\n{$workItem}", $secret);
    }

    public static function matches(string $signature, string $workItem, #[\SensitiveParameter] string $secret): bool
    {
        return hash_equals(self::of($workItem, $secret), $signature);
    }
}
