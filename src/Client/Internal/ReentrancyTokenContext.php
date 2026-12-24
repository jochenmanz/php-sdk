<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Internal\FiberLocal;

/**
 * Holds the reentrancy token of the actor call being served, so that the calls it makes carry it on, and records these calls.
 *
 * The app handler and the client that its actors use must share one instance. Both are kept per
 * Fiber, and the tasks of `Concurrent::all()` inherit them from their creator.
 *
 * @internal
 */
final readonly class ReentrancyTokenContext
{
    /** @var FiberLocal<array<string>> */
    private FiberLocal $token;

    /** @var FiberLocal<?OutgoingCalls> */
    private FiberLocal $outgoingCalls;

    public function __construct()
    {
        /** @var array<string> $none */
        $none = [];
        $this->token = new FiberLocal($none);
        /** @var ?OutgoingCalls $noCalls */
        $noCalls = null;
        $this->outgoingCalls = new FiberLocal($noCalls);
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
        $this->outgoingCalls->set(null);
    }

    /** From now on, the calls of this fiber and its tasks are recorded, until {@see clearToken()}. */
    public function recordOutgoingCalls(): OutgoingCalls
    {
        $calls = new OutgoingCalls();
        $this->outgoingCalls->set($calls);

        return $calls;
    }

    /** @return ?OutgoingCalls null outside of an actor call */
    public function outgoingCalls(): ?OutgoingCalls
    {
        return $this->outgoingCalls->get();
    }

    public function hasToken(): bool
    {
        return count($this->getToken()) > 0;
    }
}
