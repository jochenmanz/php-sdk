<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Concurrency\Internal\ContextCarrier;
use Dapr\Concurrency\Internal\ContextRegistry;

/**
 * Holds the reentrancy token of the actor call being served, so that the calls it makes carry it on.
 *
 * The incoming `ActorToken` middleware and the outbound `ActorHandler` must share one instance. The token is kept per
 * Fiber, and the tasks of `Concurrent::all()` inherit their creator's token.
 *
 * @implements ContextCarrier<array<string>>
 */
final class ReentrancyTokenContext implements ContextCarrier
{
    /** @var \WeakMap<\Fiber, array<string>> */
    private \WeakMap $fiberTokens;
    /** @var array<string> */
    private array $mainToken = [];

    public function __construct()
    {
        $this->fiberTokens = new \WeakMap();
        ContextRegistry::register($this);
    }

    /**
     * @internal part of the scheduler's context propagation
     *
     * @return array<string>
     */
    #[\Override]
    public function snapshot(): array
    {
        return $this->getToken();
    }

    /**
     * @internal part of the scheduler's context propagation
     *
     * @param array<string> $snapshot
     */
    #[\Override]
    public function restore(mixed $snapshot): void
    {
        $snapshot === [] ? $this->clearToken() : $this->setToken($snapshot);
    }

    /**
     * @return array<string> Empty array if no token is set
     */
    public function getToken(): array
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? $this->mainToken : $this->fiberTokens[$fiber] ?? [];
    }

    /**
     * @param array<string> $token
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

    public function clearToken(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainToken = [];
            return;
        }
        unset($this->fiberTokens[$fiber]);
    }

    public function hasToken(): bool
    {
        return count($this->getToken()) > 0;
    }
}
