<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\MalformedMessage;

/**
 * Turns the frames of a response into the messages and the end of its stream.
 *
 * Frames of streams that have ended still count: their headers update the compression table, and their data uses up the
 * connection's window.
 *
 * @internal
 */
final class ResponseReader
{
    /** Received bytes to collect before returning them to the connection's flow-control window. */
    private const int CREDIT_BYTES = Connection::WINDOW / 4;

    private readonly HeaderDecoder $decoder;

    /** Header block that awaits CONTINUATION frames. */
    private ?HeaderBlock $block = null;

    private int $uncredited = 0;

    /** Whether any response has started. A call that the sidecar only ended does not count. */
    public private(set) bool $hasAnswered = false;

    public function __construct(
        private readonly FrameSocket $socket,
        private readonly Multiplexer $streams,
    ) {
        $this->decoder = new HeaderDecoder();
    }

    /**
     * @throws MalformedMessage when a frame of any other kind interrupts an incomplete header block
     */
    public function checkOrder(Frame $frame): void
    {
        $continues = $frame->type === Frame::CONTINUATION ? $frame->stream : null;
        if ($continues !== $this->block?->stream) {
            throw new MalformedMessage('Unexpected frame interleaved in header block');
        }
    }

    /**
     * @throws MalformedMessage
     */
    public function onData(Frame $frame, ?Stream $stream): void
    {
        $size = strlen($frame->payload);
        // Credit the connection window immediately so one unread stream cannot stall the connection.
        $this->uncredited += $size;
        if ($this->uncredited > self::CREDIT_BYTES) {
            $this->socket->send(Frame::WINDOW_UPDATE, 0, 0, pack('N', $this->uncredited));
            $this->uncredited = 0;
        }
        if ($stream === null) {
            return;
        }
        $stream->receive($frame->content(), $size);
        if ($frame->has(Frame::END_STREAM)) {
            $this->streams->finish(
                $stream,
                new GrpcException(GrpcStatus::INTERNAL, 'The sidecar ended the call without a status'),
            );
        }
    }

    /**
     * Handles a HEADERS or CONTINUATION frame that passed {@see checkOrder()}.
     *
     * @throws MalformedMessage
     */
    public function onHeaders(Frame $frame, ?Stream $stream): void
    {
        $block = $this->block?->with($frame) ?? HeaderBlock::start($frame);
        $this->block = $block->isComplete ? null : $block;
        if (!$block->isComplete) {
            return;
        }
        $this->hasAnswered = $this->hasAnswered || !$block->endsStream;
        // Decode even for closed streams so the HPACK dynamic table stays synchronized.
        $headers = new ResponseHeaders($this->decoder->decode($block->bytes));
        if ($stream === null || !$block->endsStream && !$headers->areForeign()) {
            return;
        }
        if (!$block->endsStream) {
            // An intermediary sent a non-gRPC response; reset so its body is not parsed as protobuf.
            $this->streams->reset($stream);
        }
        $this->streams->finish($stream, $headers->failure());
    }

    /**
     * @throws MalformedMessage
     */
    public function onReset(Frame $frame, ?Stream $stream): void
    {
        $failure = new SidecarUnavailable(
            "The gRPC call was reset without an answer (HTTP/2 error {$frame->number()})",
        );
        if ($stream !== null) {
            $this->streams->finish($stream, $failure);
        }
    }
}
