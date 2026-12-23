<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Http2\Stream;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Distributes work items from a single session across worker concurrency slots.
 *
 * @internal
 */
final class WorkItemQueue
{
    /** @var array<int, PromiseInterface<string|null, mixed>> pending reads from idle slots, keyed by object ID */
    private array $idle = [];

    public function __construct(
        private readonly Channel $channel,
        private readonly Stream $stream,
    ) {}

    /**
     * Returns whether the sidecar is still accepting results. Once closed, in-flight work is discarded and redelivered.
     */
    public function isOpen(): bool
    {
        return $this->channel->acceptsCalls() && !$this->stream->isEnded();
    }

    /**
     * Waits until {@see isOpen()} turns false.
     *
     * @throws DaprException when the reason is a failure
     */
    public function awaitEnd(): void
    {
        Concurrent::race(
            fn(): null => Await::polled($this->channel->closing()),
            fn(): null => Await::polled($this->stream->ended()),
        );
    }

    /**
     * Awaits the next work item, returning `null` when the stream closes or work is no longer wanted.
     *
     * @param Closure(): bool $isWanted
     *
     * @throws DaprException on connection failure
     */
    public function next(Closure $isWanted): ?string
    {
        if (!$isWanted()) {
            return null;
        }
        $next = $this->stream->next();
        $id = spl_object_id($next);
        $this->idle[$id] = $next;
        try {
            $item = Await::polled($next);

            // Re-check after suspension in case another slot already stopped intake.
            return $isWanted() ? $item : null;
        } finally {
            unset($this->idle[$id]);
        }
    }

    /**
     * Wakes idle slots without closing the underlying stream, allowing in-flight work to report results while draining.
     */
    public function release(): void
    {
        foreach ($this->idle as $next) {
            if ($next->getState() !== PromiseInterface::PENDING) {
                continue;
            }
            $next->resolve(null);
        }
    }
}
