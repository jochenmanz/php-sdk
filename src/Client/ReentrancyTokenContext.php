<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * Request-scoped context for actor reentrancy tokens.
 *
 * Replaces the static mutable state in ActorToken with a container-managed service.
 */
class ReentrancyTokenContext
{
    /** @var \WeakMap<\Fiber, array<string>> */
    private \WeakMap $fiberTokens;
    /** @var array<string> */
    private array $mainToken = [];

    public function __construct()
    {
        $this->fiberTokens = new \WeakMap();
    }

    /**
     * Get the current reentrancy token.
     *
     * @return array<string> Empty array if no token is set
     */
    public function getToken(): array
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? $this->mainToken : $this->fiberTokens[$fiber] ?? [];
    }

    /**
     * Set the reentrancy token.
     *
     * @param array<string> $token Token from Dapr-Reentrancy-Id header
     */
    public function setToken(#[\SensitiveParameter] array $token): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainToken = $token;
            return;
        }
        $this->fiberTokens[$fiber] = $token;
    }

    /**
     * Clear the reentrancy token.
     */
    public function clearToken(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainToken = [];
            return;
        }
        unset($this->fiberTokens[$fiber]);
    }

    /**
     * Check if a token is currently set.
     */
    public function hasToken(): bool
    {
        return count($this->getToken()) > 0;
    }
}
