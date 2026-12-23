<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Serves one method that other apps call through service invocation (`$client->invoke->invoke('this-app', 'method')`).
 *
 * A `Closure` with the same parameter and return types is accepted wherever a handler is registered.
 */
interface InvocationHandler
{
    /**
     * @return mixed `null` returns an empty `200`, a PSR-7 response is sent unchanged, and any other value is
     *               JSON-encoded as the body of a `200`. Throwing returns `500`.
     */
    public function handle(InvocationEvent $event): mixed;
}
