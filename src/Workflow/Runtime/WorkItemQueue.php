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
 * The work items of one session, taken by the slots of the worker.
 *
 * @internal
 */
final class WorkItemQueue
{
    /** @var array<int, PromiseInterface<string|null, mixed>> what the idle slots wait for, by object ID */
    private array $idle = [];

    public function __construct(
        private readonly Channel $channel,
        private readonly Stream $stream,
    ) {}

    /**
     * Whether the sidecar still takes results. Once the stream ends, it ignores them and hands the work out again.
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
     * Waits for the next work item; null when there will be none, or none is wanted.
     *
     * @param Closure(): bool $isWanted
     *
     * @throws DaprException when the connection fails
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

            // Asked again, because another slot may have run in between
            return $isWanted() ? $item : null;
        } finally {
            unset($this->idle[$id]);
        }
    }

    /**
     * Ends the wait of the idle slots. The stream itself stays open for the busy ones: their results
     * need it.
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
