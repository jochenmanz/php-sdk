<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Closure;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\MalformedMessage;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Throwable;

/**
 * One bidirectional gRPC stream on a {@see Connection}.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods — both directions of the stream share its state
// @mago-expect lint:kan-defect — one small branch per event in the life of a call
final class Stream
{
    /** Sentinel length for compressed frames (no compression was negotiated). */
    private const int COMPRESSED = PHP_INT_MAX;

    /** Length-prefix header size: 1 compression flag byte + 4-byte message length. */
    private const int PREFIX_BYTES = 5;

    private const int LARGEST_MESSAGE = 128 * 1024 * 1024;

    /** Maximum queued inbound messages before applying backpressure (withholding WINDOW_UPDATE). */
    private const int INBOX_LIMIT = 64;
    private const int INBOX_BYTES = 4 * 1024 * 1024;

    private int $queuedBytes = 0;

    private StreamPhase $phase = StreamPhase::Open;

    private ?Throwable $failure = null;

    /** Partial inbound bytes awaiting completion of the next length-prefixed message. */
    private string $partial = '';

    /** @var list<string> */
    private array $inbox = [];

    /** @var list<Promise> pending readers, served FIFO */
    private array $readers = [];

    private readonly EndSignal $end;

    private string $outgoing = '';

    /** Inbound bytes withheld from WINDOW_UPDATE because the inbox is full. */
    private int $withheld = 0;

    /**
     * @param Closure(PromiseInterface): void $wait drives the connection until `$promise` settles
     */
    public function __construct(
        public readonly int $id,
        private int $sendWindow,
        public readonly ?float $deadline,
        private readonly Multiplexer $streams,
        private readonly Closure $wait,
    ) {
        $this->end = new EndSignal($wait);
    }

    /**
     * A message for a call that has ended is dropped: the server may end it at any time.
     *
     * @throws IllegalStateTransition after {@see finish()}
     */
    public function send(string $message): void
    {
        if ($this->phase === StreamPhase::Ended) {
            return;
        }
        if ($this->phase !== StreamPhase::Open) {
            throw IllegalStateTransition::of($this, $this->phase, 'send');
        }
        $this->outgoing .= "\x00" . pack('N', strlen($message)) . $message;
        $this->streams->push($this);
    }

    /**
     * Half-closes the client side; the server may continue sending messages.
     */
    public function finish(): void
    {
        if ($this->phase === StreamPhase::Open) {
            $this->phase = StreamPhase::Finishing;
            $this->streams->push($this);
        }
    }

    /**
     * Returns the next message, or `null` when the server closes cleanly or {@see cancel()} is called.
     * Buffered messages are delivered before any trailing error.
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
        // A reader that was released or cancelled would stay until the next message, which may take days on a quiet stream.
        $this->readers = array_values(array_filter(
            $this->readers,
            static fn(PromiseInterface $reader): bool => $reader->getState() === PromiseInterface::PENDING,
        ));
        $this->readers[] = $promise;
        $this->deliver();

        return $promise;
    }

    /**
     * Fulfilled when the stream ends (even if unread messages remain); rejected if it failed.
     *
     * @return PromiseInterface<null, mixed>
     */
    public function ended(): PromiseInterface
    {
        return $this->end->promise();
    }

    /**
     * Cancels the stream and discards any unread messages.
     */
    public function cancel(): void
    {
        if ($this->phase === StreamPhase::Ended) {
            return;
        }
        $this->streams->reset($this);
        $this->inbox = [];
        $this->queuedBytes = 0;
        $this->partial = '';
        $this->end(null);
    }

    /**
     * Adjusts the stream send window by `$bytes` (may be negative after a SETTINGS change).
     */
    public function widen(int $bytes): void
    {
        $this->sendWindow = Frame::adjustWindow($this->sendWindow, $bytes);
    }

    /**
     * Dequeues up to `$limit` outbound bytes, bounded by the send window.
     *
     * @return array{string, bool}|null payload chunk and END_STREAM flag, or `null` if nothing is ready to send
     */
    public function take(int $limit): ?array
    {
        if ($this->phase !== StreamPhase::Open && $this->phase !== StreamPhase::Finishing) {
            return null;
        }
        $bytes = substr($this->outgoing, 0, max(0, min($limit, $this->sendWindow)));
        $last = $this->phase === StreamPhase::Finishing && strlen($bytes) === strlen($this->outgoing);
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
     *
     * @throws MalformedMessage when the server sends more than the window allows
     */
    public function receive(string $bytes, int $size): void
    {
        $this->withheld += $size;
        if ($this->withheld > Connection::STREAM_WINDOW) {
            throw new MalformedMessage('The sidecar ignores the flow-control window of a call');
        }
        $this->partial .= $bytes;
        while (($length = $this->nextLength()) !== null) {
            if ($length > self::LARGEST_MESSAGE) {
                $this->streams->reset($this);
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
            $this->queuedBytes += $length;
            $this->inbox[] = substr($this->partial, self::PREFIX_BYTES, $length);
            $this->partial = substr($this->partial, self::PREFIX_BYTES + $length);
        }
        // Credit window bytes immediately so messages larger than the window can finish arriving.
        $this->deliver();
    }

    /**
     * @param Throwable|null $failure null on graceful close
     */
    public function end(?Throwable $failure): void
    {
        if ($this->phase === StreamPhase::Ended) {
            return;
        }
        $this->phase = StreamPhase::Ended;
        $failure ??= $this->partial === '' ? null : new GrpcException(GrpcStatus::INTERNAL, 'Incomplete gRPC message');
        $this->partial = '';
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
     * Returns the next message length once complete, or immediately if the header is invalid/oversized.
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

    // @mago-expect lint:halstead — resolves each reader with a message, failure, or EOF
    private function deliver(): void
    {
        while ($this->readers !== [] && ($this->inbox !== [] || $this->phase === StreamPhase::Ended)) {
            $reader = array_shift($this->readers);
            if ($reader->getState() !== PromiseInterface::PENDING) {
                continue; // cancelled along with the awaiting task
            }
            match (true) {
                $this->inbox !== [] => $reader->resolve($this->dequeue()),
                $this->failure !== null => $reader->reject($this->failure),
                default => $reader->resolve(null),
            };
        }
        $this->release();
    }

    private function dequeue(): string
    {
        $message = array_shift($this->inbox) ?? throw new \LogicException('Empty inbox');
        $this->queuedBytes -= strlen($message);

        return $message;
    }

    private function release(): void
    {
        if (
            $this->withheld > 0
            && count($this->inbox) < self::INBOX_LIMIT
            && $this->queuedBytes < self::INBOX_BYTES
            && $this->phase !== StreamPhase::Ended
        ) {
            [$bytes, $this->withheld] = [$this->withheld, 0];
            $this->streams->credit($this, $bytes);
        }
    }
}
