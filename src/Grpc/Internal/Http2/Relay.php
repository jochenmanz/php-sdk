<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * Passes the bytes of an HTTP/2 connection on between a worker and the sidecar, and answers the pings of the sidecar itself.
 *
 * Runs in a process of its own, see {@see RelayProcess}.
 *
 * @internal
 */
final class Relay
{
    /** Seconds the sidecar gets to take what the worker has sent before it closed the connection. */
    public const float CLOSING_TIME = 2.0;

    private const int PREFACE_BYTES = 24;
    private const int HEADER_BYTES = 9;

    private readonly RelaySocket $sidecar;

    private readonly RelaySocket $worker;

    /** Received from the sidecar, but not a complete frame yet. */
    private string $incoming = '';

    /** Received from the worker, but not a complete frame yet: a ping must not be answered in the middle of one. */
    private string $outgoing = '';

    private bool $hasPreface = false;

    /**
     * @param resource $sidecar
     * @param resource $worker
     */
    public function __construct($sidecar, $worker)
    {
        $this->sidecar = new RelaySocket($sidecar);
        $this->worker = new RelaySocket($worker);
    }

    /**
     * Returns once one side has ended and the other one has everything that it has sent.
     */
    public function run(): void
    {
        $until = INF;
        while (!$this->isDone() && ($left = $until - (hrtime(true) / 1e9)) > 0) {
            RelaySocket::wait(min($left, 60.0), $this->sidecar, $this->worker);
            $this->outgoing .= $this->worker->receive();
            $this->sidecar->send($this->completeFrames());
            $this->incoming .= $this->sidecar->receive();
            $this->worker->send($this->withoutPings());
            if ($this->sidecar->hasEnded) {
                $this->worker->send($this->incoming);
                $this->incoming = '';
            }
            if ($this->worker->hasEnded) {
                $until = min($until, (hrtime(true) / 1e9) + self::CLOSING_TIME);
            }
        }
    }

    private function isDone(): bool
    {
        return (
            $this->worker->hasEnded && $this->sidecar->isFlushed()
            || $this->sidecar->hasEnded && $this->worker->isFlushed()
        );
    }

    private function completeFrames(): string
    {
        $end = 0;
        if (!$this->hasPreface) {
            if (strlen($this->outgoing) < self::PREFACE_BYTES) {
                return '';
            }
            $this->hasPreface = true;
            $end = self::PREFACE_BYTES;
        }
        while (strlen($this->outgoing) >= ($end + self::HEADER_BYTES)) {
            /** @var array{high: int, low: int} $length */
            $length = unpack('Chigh/nlow', $this->outgoing, $end);
            $next = $end + self::HEADER_BYTES + (($length['high'] << 16) | $length['low']);
            if ($next > strlen($this->outgoing)) {
                break;
            }
            $end = $next;
        }
        $complete = substr($this->outgoing, 0, $end);
        $this->outgoing = substr($this->outgoing, $end);

        return $complete;
    }

    private function withoutPings(): string
    {
        $kept = '';
        $offset = 0;
        $start = 0;
        while (($frame = Frame::read($this->incoming, $offset)) !== null) {
            if (strlen($frame->payload) > Frame::DEFAULT_SIZE) {
                // Not HTTP/2, which the worker reports
                $kept .= substr($this->incoming, $start);
                $this->incoming = '';

                return $kept;
            }
            if ($frame->type === Frame::PING && !$frame->has(Frame::ACK)) {
                $this->sidecar->send(Frame::encode(Frame::PING, Frame::ACK, 0, $frame->payload));
            } else {
                $kept .= substr($this->incoming, $start, $offset - $start);
            }
            $start = $offset;
        }
        $this->incoming = substr($this->incoming, $start);

        return $kept;
    }
}
