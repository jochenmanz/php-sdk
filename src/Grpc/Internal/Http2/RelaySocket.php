<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * One side of a {@see Relay}. It keeps what the peer does not take yet, so that neither side holds up the other.
 *
 * @internal
 */
final class RelaySocket
{
    /** Whether nothing more is to come. */
    public private(set) bool $hasEnded = false;

    private string $unsent = '';

    /**
     * @param resource $socket
     */
    public function __construct(
        private $socket,
    ) {
        stream_set_blocking($socket, false);
    }

    /**
     * Waits until one of them has something to read, or accepts more of what is unsent.
     */
    public static function wait(float $seconds, self ...$sockets): void
    {
        $open = array_filter($sockets, static fn(self $socket): bool => !$socket->hasEnded);
        $waiting = array_filter($sockets, static fn(self $socket): bool => !$socket->isFlushed());
        $readable = array_map(self::stream(...), $open);
        $writable = array_map(self::stream(...), $waiting);
        $except = [];
        stream_select($readable, $writable, $except, 0, (int) ($seconds * 1_000_000));
        array_walk($waiting, static fn(self $socket) => $socket->send(''));
    }

    /**
     * @return resource
     */
    private static function stream(self $socket): mixed
    {
        return $socket->socket;
    }

    public function receive(): string
    {
        $received = '';
        while (!$this->hasEnded) {
            $bytes = fread($this->socket, 262_144);
            $received .= (string) $bytes;
            $this->hasEnded = $bytes === false || feof($this->socket);
            if ($bytes === '') {
                break;
            }
        }

        return $received;
    }

    public function send(string $bytes): void
    {
        $this->unsent .= $bytes;
        while ($this->unsent !== '') {
            $written = fwrite($this->socket, $this->unsent);
            if ($written === 0) {
                return;
            }
            // Nobody reads any more; what the peer has sent before still counts
            $this->unsent = $written === false ? '' : substr($this->unsent, $written);
        }
    }

    public function isFlushed(): bool
    {
        return $this->unsent === '';
    }
}
