<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Resets the services of the app, as Symfony does between two requests or messages.
 *
 * @internal
 */
final readonly class FreshServices
{
    /**
     * @param ?object $doctrine Symfony resets only what exists already. A handler that takes the entity manager does not create
     *                          the registry, which is what resets the manager.
     */
    public function __construct(
        private ?ResetInterface $services = null,
        ?object $doctrine = null,
    ) {}

    public function reset(): void
    {
        $this->services?->reset();
    }
}
