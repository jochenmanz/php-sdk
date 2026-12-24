<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

/**
 * @internal
 */
interface HandlerResolver
{
    /**
     * @throws \Throwable when the identifier cannot be resolved
     */
    public function resolve(string $id): object;
}
