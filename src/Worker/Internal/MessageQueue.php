<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Http2\Stream;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Distributes the messages of one gRPC stream across worker concurrency slots.
 *
 * @internal
 */
final class MessageQueue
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
     * Returns whether answers can still be sent over the stream itself, which works until it ends. During a graceful drain
     * the sidecar accepts no new calls, but it still reads the streams it has.
     */
    public function canAnswer(): bool
    {
        return !$this->stream->isEnded();
    }

    /**
     * Lets idle slots end when the sidecar starts to drain. For queues whose answers go over the stream itself, so that
     * the work in progress can be finished.
     *
     * @throws DaprException when the connection is lost
     */
    public function releaseWhenDraining(): never
    {
        Await::polled($this->channel->closing());
        $this->release();
        while (true) {
            Concurrent::delay(60.0);
        }
    }

    /**
     * Waits until the stream ends.
     *
     * @throws DaprException when the reason is a failure
     */
    public function awaitStreamEnd(): void
    {
        Await::polled($this->stream->ended());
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
     * Awaits the next message, returning `null` when the stream closes or work is no longer wanted.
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

    /**
     * Answers over the stream; for streams in which both sides send.
     */
    public function send(string $message): void
    {
        $this->stream->send($message);
    }

    /**
     * Half-closes the stream and waits until the sidecar has read every answer. It confirms that by ending the stream,
     * with an error status.
     *
     * @param float $seconds how long the sidecar may take
     */
    public function finish(float $seconds): void
    {
        $this->stream->finish();
        try {
            Concurrent::race(
                fn(): null => Await::polled($this->stream->ended()),
                static fn() => Concurrent::delay($seconds),
            );
        } catch (DaprException) { // @mago-expect lint:no-empty-catch-clause — the normal end of a half-closed stream
        }
    }
}
