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
    private array $token = [];

    /**
     * Get the current reentrancy token.
     *
     * @return array<string> Empty array if no token is set
     */
    public function getToken(): array
    {
        return $this->token;
    }

    /**
     * Set the reentrancy token.
     *
     * @param array<string> $token Token from Dapr-Reentrancy-Id header
     */
    public function setToken(array $token): void
    {
        $this->token = $token;
    }

    /**
     * Clear the reentrancy token.
     */
    public function clearToken(): void
    {
        $this->token = [];
    }

    /**
     * Check if a token is currently set.
     */
    public function hasToken(): bool
    {
        // @mago-expect lint:no-insecure-comparison — empty array check, not sensitive data
        return $this->token !== [];
    }
}
