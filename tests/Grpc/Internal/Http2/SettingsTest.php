<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Closure;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Tests\Mocks\GrpcServer;
use PHPUnit\Framework\Attributes\DataProvider;

final class SettingsTest extends ConnectionTestCase
{
    public function testPingsAndSettingsAreAnswered(): void
    {
        $server = new GrpcServer();
        $server->client->call('/Service/Watch', []);
        $server->write(Frame::PING, 0, 0, '12345678');
        $server->write(Frame::PING, Frame::ACK, 0, 'not mine');
        $server->write(Frame::SETTINGS, Frame::ACK, 0, '');
        $this->settle();

        $answers = array_filter($server->control, static fn(Frame $frame): bool => $frame->has(Frame::ACK));
        self::assertSame(
            [[Frame::SETTINGS, ''], [Frame::PING, '12345678']],
            array_values(array_map(static fn(Frame $frame): array => [$frame->type, $frame->payload], $answers)),
        );
    }

    public function testAQueuedCallSendsNothingUntilASlotIsFree(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 1));
        $first = $server->client->call('/Service/First', []);
        $cancelled = $server->client->call('/Service/Cancelled', []);
        $next = $server->client->call('/Service/Next', []);
        $next->send('queued');
        $next->finish();
        $cancelled->cancel();
        $server->tick();
        self::assertSame([1], array_keys($server->headers));
        self::assertSame([], $server->messages);
        self::assertNotContains(3, array_column($server->control, 'stream'));
        $server->end($first->id);
        $server->tick();
        self::assertSame([1, 5], array_keys($server->headers));
        self::assertSame(['queued'], $server->messages[5]);
        self::assertArrayHasKey(5, $server->finished);
    }

    public function testAQueuedCallCanExpireBeforeSettingsAllowIt(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 0));
        $expired = $server->client->call('/Service/Expired', [], 0.0);
        $server->client->call('/Service/Next', []);
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 1));
        $server->tick();
        self::assertSame([3], array_keys($server->headers));
        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('in time');
        $expired->next()->wait();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([4, 2147483648])]
    #[\PHPUnit\Framework\Attributes\TestWith([5, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([5, 16777216])]
    public function testInvalidSettingsEndTheConnection(int $id, int $value): void
    {
        $server = new GrpcServer();
        $stream = $server->client->call('/Service/Request', []);
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', $id, $value));
        $this->expectException(MalformedMessage::class);
        $stream->next()->wait();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([0, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([1, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([0, 2147483647])]
    #[\PHPUnit\Framework\Attributes\TestWith([1, 2147483647])]
    public function testInvalidWindowCreditIsRejected(int $id, int $value): void
    {
        $server = new GrpcServer();
        $stream = $server->client->call('/Service/Request', []);
        $server->write(Frame::WINDOW_UPDATE, 0, $id, pack('N', $value));
        $this->expectException(MalformedMessage::class);
        $stream->next()->wait();
    }

    public function testFramesOfAnUnknownTypeAreIgnored(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->write(0x20, 0xFF, 1, 'extension');
        $server->respond(1, 'one');

        self::assertSame('one', $call->next()->wait());
    }

    /**
     * @param Closure(GrpcServer): void $break
     */
    #[DataProvider('brokenConnections')]
    public function testAViolationOfTheProtocolEndsTheConnection(Closure $break, string $message): void
    {
        $server = new GrpcServer();
        $calls = [$server->client->call('/Service/Watch', []), $server->client->call('/Service/Watch', [])];
        $break($server);

        self::assertFalse($server->client->acceptsCalls());
        self::assertFalse($server->client->isDraining());
        self::assertSame(0, $server->client->inFlight());
        foreach ([$calls[0]->next(), $calls[1]->ended(), $server->client->closing()] as $promise) {
            try {
                $promise->wait();
                self::fail('The connection must be lost');
            } catch (SidecarUnavailable|MalformedMessage $lost) {
                self::assertStringContainsString($message, $lost->getMessage());
            }
        }
    }

    /** @return iterable<string, array{Closure(GrpcServer): void, string}> */
    public static function brokenConnections(): iterable
    {
        $settings = 'Invalid SETTINGS frame';
        yield 'settings of a stream' => [
            static fn(GrpcServer $server) => $server->write(Frame::SETTINGS, 0, 1, ''),
            $settings,
        ];
        yield 'incomplete setting' => [
            static fn(GrpcServer $server) => $server->write(Frame::SETTINGS, 0, 0, '12345'),
            $settings,
        ];
        yield 'acknowledgement with settings' => [
            static fn(GrpcServer $server) => $server->write(Frame::SETTINGS, Frame::ACK, 0, pack('nN', 3, 1)),
            $settings,
        ];
        yield 'valid setting before an invalid one' => [
            static fn(GrpcServer $server) => $server->write(Frame::SETTINGS, 0, 0, pack('nNnN', 4, 1 << 20, 5, 1)),
            'Invalid maximum frame size',
        ];
        yield 'window that overflows between two settings' => [
            static function (GrpcServer $server): void {
                $server->write(Frame::WINDOW_UPDATE, 0, 1, pack('N', 1 << 20));
                $server->write(Frame::SETTINGS, 0, 0, pack('nNnN', 4, 0x7FFF_FFFF, 4, 1));
            },
            'window overflow',
        ];
        yield 'endless header block' => [
            static function (GrpcServer $server): void {
                $server->write(Frame::HEADERS, 0, 1, str_repeat('x', 16_384));
                for ($part = 0; $part < 16; $part++) {
                    $server->write(Frame::CONTINUATION, 0, 1, str_repeat('x', 16_384));
                }
            },
            'Header block exceeds maximum size',
        ];
        yield 'continuation without headers' => [
            static fn(GrpcServer $server) => $server->write(Frame::CONTINUATION, Frame::END_HEADERS, 1, ''),
            'interleaved in header block',
        ];
        yield 'reset without a reason' => [
            static fn(GrpcServer $server) => $server->write(Frame::RST_STREAM, 0, 1, ''),
            'Truncated HTTP/2 frame',
        ];
        yield 'incomplete goodbye' => [
            static fn(GrpcServer $server) => $server->write(Frame::GOAWAY, 0, 0, pack('N', 3)),
            'incomplete frame',
        ];
        yield 'goodbye because of an error, with frames after it' => [
            static fn(GrpcServer $server) => $server->raw(
                Frame::encode(Frame::GOAWAY, 0, 0, pack('NN', 3, 11))
                . Frame::encode(Frame::DATA, 0, 1, "\0\0\0\0\1x")
                . Frame::encode(Frame::SETTINGS, 0, 1, ''),
            ),
            'HTTP/2 error 11',
        ];
    }

    public function testAFrameForAQueuedCallEndsTheConnection(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 0));
        $queued = $server->client->call('/Service/Watch', []);
        $server->write(Frame::WINDOW_UPDATE, 0, 1, pack('N', 1));

        $this->expectException(MalformedMessage::class);
        $this->expectExceptionMessage('unopened stream');
        $queued->next()->wait();
    }

    public function testTooFewConcurrentStreamsEndTheConnection(): void
    {
        $server = new GrpcServer();
        $server->client->requireConcurrentStreams(2);
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 2));
        self::assertTrue($server->client->acceptsCalls());
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 1));
        self::assertFalse($server->client->acceptsCalls());

        $this->expectException(InsufficientStreamCapacity::class);
        $this->expectExceptionMessage('needs 2 concurrent HTTP/2 streams, the peer permits 1');
        $server->client->requireConcurrentStreams(2);
    }
}
