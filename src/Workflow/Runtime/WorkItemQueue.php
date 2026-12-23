<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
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
        private readonly Stream $stream,
    ) {}

    /**
     * Waits for the next work item; null when there will be none.
     *
     * @throws DaprException when the connection fails
     */
    public function next(): ?string
    {
        $next = $this->stream->next();
        $id = spl_object_id($next);
        $this->idle[$id] = $next;
        try {
            return Await::polled($next);
        } finally {
            unset($this->idle[$id]);
        }
    }

    /**
     * Ends the wait of the idle slots. The stream itself stays open for the busy ones: once it closes, the sidecar hands
     * their work out again and ignores their results.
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
