<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Turns a handler identifier into a handler object. A host with a container passes a resolver backed by it, so
 * handlers stay ordinary services.
 */
interface HandlerResolver
{
    /**
     * @throws \Throwable when the identifier cannot be resolved
     */
    public function resolve(string $id): object;
}
