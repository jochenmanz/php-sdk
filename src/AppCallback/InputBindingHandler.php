<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Handles the events of one input binding.
 *
 * A `Closure` with the same parameter and return shape is accepted wherever a handler is registered.
 */
interface InputBindingHandler
{
    /**
     * @return mixed `null` returns an empty `200`. Any other value is JSON-encoded as the response body. Dapr 1.19
     *               reads that body on HTTP but does not act on the `state` or `to` fields the binding docs describe,
     *               so call the state and output-binding APIs yourself to save state or forward data. Throwing
     *               returns `500`, so the sidecar treats the event as failed and applies the binding's resiliency
     *               policy.
     */
    public function handle(BindingEvent $event): mixed;
}
