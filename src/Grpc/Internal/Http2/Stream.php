<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Closure;
use Dapr\Exceptions\GrpcException;
use Dapr\Grpc\GrpcStatus;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Throwable;

/**
 * One gRPC call on a {@see Connection}: messages go out and come in until each side is done.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods — both directions of one call share its state
final class Stream
{
    /** Before each message: whether it is compressed, and its length. */
    /** Stands for the length of a message that cannot be read, since no compression was offered. */
    private const int COMPRESSED = PHP_INT_MAX;

    private const int PREFIX_BYTES = 5;

    private const int LARGEST_MESSAGE = 128 * 1024 * 1024;

    /** Messages that wait to be read before the server is asked to pause. */
    private const int INBOX_LIMIT = 64;

    private StreamPhase $phase = StreamPhase::Open;

    private ?Throwable $failure = null;

    /** Received bytes that do not yet make a whole message. */
    private string $partial = '';

    /** @var list<string> */
    private array $inbox = [];

    /** @var list<Promise> readers that wait for a message, first come first served */
    private array $readers = [];

    private readonly EndSignal $end;

    private string $outgoing = '';

    private bool $finishing = false;

    /** Received bytes the server may not replace yet, because the inbox is full. */
    private int $withheld = 0;

    /**
     * @param Closure(self, int): void $credit allows the server to send that many more bytes
     * @param Closure(self): void $flush sends what the stream has queued
     * @param Closure(self): void $reset tells the server that the stream is given up
     * @param Closure(PromiseInterface): void $wait drives the connection until the promise is settled
     */
    // @mago-expect lint:excessive-parameter-list — the stream's side of the connection
    public function __construct(
        public readonly int $id,
        private int $sendWindow,
        private readonly ?float $deadline,
        private readonly Closure $credit,
        private readonly Closure $flush,
        private readonly Closure $reset,
        private readonly Closure $wait,
    ) {
        $this->end = new EndSignal($wait);
    }

    public function send(string $message): void
    {
        $this->outgoing .= "\x00" . pack('N', strlen($message)) . $message;
        ($this->flush)($this);
    }

    /**
     * Says that no more messages will be sent. The server may go on sending.
     */
    public function finish(): void
    {
        $this->finishing = true;
        ($this->flush)($this);
    }

    /**
     * The next message, or null when the server ended the call without an error or {@see cancel()} did. Messages that
     * arrived before an error are delivered first.
     *
     * @return PromiseInterface<string|null, mixed>
     */
    public function next(): PromiseInterface
    {
        $wait = $this->wait;
        $promise = new Promise(static function () use (&$promise, $wait): void {
            if ($promise instanceof PromiseInterface) {
                $wait($promise);
            }
        });
        $this->readers[] = $promise;
        $this->deliver();

        return $promise;
    }

    /**
     * Fulfilled once the call has ended, even if messages wait to be read, and rejected when it failed.
     *
     * @return PromiseInterface<null, mixed>
     */
    public function ended(): PromiseInterface
    {
        return $this->end->promise();
    }

    /**
     * Gives the call up. What has not been read yet is dropped.
     */
    public function cancel(): void
    {
        if ($this->phase === StreamPhase::Ended) {
            return;
        }
        ($this->reset)($this);
        $this->inbox = [];
        $this->end(null);
    }

    /**
     * The server allows that many more bytes, or fewer when it is negative.
     */
    public function widen(int $bytes): void
    {
        $this->sendWindow += $bytes;
    }

    /**
     * Takes at most `$limit` bytes that wait to be sent, as far as the server allows.
     *
     * @return array{string, bool}|null the bytes and whether they are the last ones; null when there is nothing to send
     */
    public function take(int $limit): ?array
    {
        if ($this->phase !== StreamPhase::Open) {
            return null;
        }
        $bytes = substr($this->outgoing, 0, max(0, min($limit, $this->sendWindow)));
        $last = $this->finishing && strlen($bytes) === strlen($this->outgoing);
        if ($bytes === '' && !$last) {
            return null;
        }
        $this->outgoing = substr($this->outgoing, strlen($bytes));
        $this->sendWindow -= strlen($bytes);
        if ($last) {
            $this->phase = StreamPhase::Finished;
        }

        return [$bytes, $last];
    }

    /**
     * @param int $size what the frame counts against the window, padding included
     */
    public function receive(string $bytes, int $size): void
    {
        $this->partial .= $bytes;
        while (($length = $this->nextLength()) !== null) {
            if ($length > self::LARGEST_MESSAGE) {
                ($this->reset)($this);
                $this->end(
                    $length === self::COMPRESSED
                        ? new GrpcException(GrpcStatus::INTERNAL, 'The sidecar sent a compressed message')
                        : new GrpcException(
                            GrpcStatus::RESOURCE_EXHAUSTED,
                            'The sidecar sent a message that is too large',
                        ),
                );

                return;
            }
            $this->inbox[] = substr($this->partial, self::PREFIX_BYTES, $length);
            $this->partial = substr($this->partial, self::PREFIX_BYTES + $length);
        }
        // Credit the bytes now and not when a message is read: one larger than the window would never be complete
        $this->withheld += $size;
        $this->deliver();
        $this->release();
    }

    /**
     * @param Throwable|null $failure null for a call that ended well
     */
    public function end(?Throwable $failure): void
    {
        if ($this->phase === StreamPhase::Ended) {
            return;
        }
        $this->phase = StreamPhase::Ended;
        $this->failure = $failure;
        $this->deliver();
        $this->end->give($failure);
    }

    public function isEnded(): bool
    {
        return $this->phase === StreamPhase::Ended;
    }

    public function isLate(float $now): bool
    {
        return $this->deadline !== null && $now >= $this->deadline;
    }

    /**
     * The length of the next message once it is complete, or at once when it cannot be accepted.
     */
    private function nextLength(): ?int
    {
        if (strlen($this->partial) < self::PREFIX_BYTES) {
            return null;
        }
        /** @var array{compressed: int, length: int} $prefix */
        $prefix = unpack('Ccompressed/Nlength', $this->partial);
        if ($prefix['compressed'] !== 0) {
            return self::COMPRESSED;
        }
        $complete = strlen($this->partial) >= (self::PREFIX_BYTES + $prefix['length']);

        return $complete || $prefix['length'] > self::LARGEST_MESSAGE ? $prefix['length'] : null;
    }

    // @mago-expect lint:halstead — a reader gets a message, the failure or the end
    private function deliver(): void
    {
        while ($this->readers !== [] && ($this->inbox !== [] || $this->phase === StreamPhase::Ended)) {
            $reader = array_shift($this->readers);
            if ($reader->getState() !== PromiseInterface::PENDING) {
                continue; // cancelled, with the task that waited
            }
            match (true) {
                $this->inbox !== [] => $reader->resolve(array_shift($this->inbox)),
                $this->failure !== null => $reader->reject($this->failure),
                default => $reader->resolve(null),
            };
        }
        $this->release();
    }

    private function release(): void
    {
        if ($this->withheld > 0 && count($this->inbox) < self::INBOX_LIMIT && $this->phase !== StreamPhase::Ended) {
            [$bytes, $this->withheld] = [$this->withheld, 0];
            ($this->credit)($this, $bytes);
        }
    }
}
