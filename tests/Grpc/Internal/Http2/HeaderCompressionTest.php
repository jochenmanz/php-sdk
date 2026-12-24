<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\Http2\HeaderDecoder;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Tests\Mocks\GrpcServer;

final class HeaderCompressionTest extends ConnectionTestCase
{
    public function testHeadersMayBeSplitPaddedAndCompressed(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        // Padding of two bytes, a priority, and `:status: 200` from the static table
        $server->write(Frame::HEADERS, 0x4 | 0x8 | 0x20, 1, "\x02\x00\x00\x00\x00\x10\x88\x00\x00");
        $trailers = GrpcServer::block(['grpc-status' => '3', 'grpc-message' => 'split']);
        $server->write(Frame::HEADERS, Frame::END_STREAM, 1, substr($trailers, 0, 7));
        $server->write(Frame::CONTINUATION, Frame::END_HEADERS, 1, substr($trailers, 7));

        $this->expectExceptionMessage('INVALID_ARGUMENT: split');
        $this->inTask(static fn(): ?string => Await::polled($call->next()));
    }

    public function testHeaderCompressionFollowsTheStandardsExamples(): void
    {
        // RFC 7541, C.4 and C.6.3, with the dynamic table between them
        $decoder = new HeaderDecoder();
        $request = [':method' => 'GET', ':scheme' => 'http', ':path' => '/', ':authority' => 'www.example.com'];
        self::assertSame($request, $decoder->decode((string) hex2bin('828684418cf1e3c2e5f23a6ba0ab90f4ff')));
        self::assertSame(
            [...$request, 'cache-control' => 'no-cache'],
            $decoder->decode((string) hex2bin('828684be5886a8eb10649cbf')),
        );

        $long = str_repeat('ü', 200);
        self::assertSame(['x' => $long], new HeaderDecoder()->decode(HeaderDecoder::encode('x', $long)));
        // Clearing the dynamic table evicts previously indexed entries.
        $this->expectException(MalformedMessage::class);
        $decoder->decode("\x20\xBE");
    }

    #[\PHPUnit\Framework\Attributes\TestWith(["\xff"])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\x00"])]
    public function testInvalidHuffmanPaddingIsRejected(string $bytes): void
    {
        $this->expectException(MalformedMessage::class);
        \Dapr\Grpc\Internal\Http2\HuffmanCode::decode($bytes);
    }

    public function testHeadersOfACancelledCallStillUpdateTheCompressionTable(): void
    {
        $server = new GrpcServer();
        $cancelled = $server->client->call('/Service/Watch', []);
        $call = $server->client->call('/Service/Watch', []);
        $cancelled->cancel();
        // The first block adds an entry to the dynamic table, the second refers to it as index 62
        $server->write(Frame::HEADERS, 5, 1, "\x40\x0Bgrpc-status\x012");
        $server->write(Frame::HEADERS, 5, 3, "\xBE");

        try {
            $call->next()->wait();
            self::fail('The call must fail');
        } catch (GrpcException $failure) {
            self::assertSame(GrpcStatus::UNKNOWN, $failure->status);
        }
        self::assertTrue($server->client->acceptsCalls());
    }
}
