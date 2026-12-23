<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Concurrency\Internal\FiberLocal;

/**
 * Request-scoped context for actor reentrancy tokens.
 *
 * The token is kept per fiber, and the tasks of `Concurrent::all()` inherit their creator's token.
 */
final readonly class ReentrancyTokenContext
{
    /** @var FiberLocal<array<string>> */
    private FiberLocal $token;

    public function __construct()
    {
        /** @var array<string> $none */
        $none = [];
        $this->token = new FiberLocal($none);
    }

    /**
     * @return array<string> Empty array if no token is set
     */
    public function getToken(): array
    {
        return $this->token->get();
    }

    /**
     * @param array<string> $token
     */
    public function setToken(#[\SensitiveParameter] array $token): void
    {
        $this->token->set($token);
    }

    public function clearToken(): void
    {
        $this->setToken([]);
    }

    public function hasToken(): bool
    {
        return count($this->getToken()) > 0;
    }
}
