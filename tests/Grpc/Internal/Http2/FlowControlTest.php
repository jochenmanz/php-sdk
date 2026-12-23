<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Dapr\Concurrency\Internal\Await;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\Http2\FrameSocket;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Tests\Mocks\GrpcServer;

final class FlowControlTest extends ConnectionTestCase
{
    public function testAMessageLargerThanTheWindowArrivesWhole(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $large = random_bytes(3 << 20);
        $server->respond(1, $large, 'next');

        self::assertTrue($this->inTask(static fn(): ?string => Await::polled($call->next())) === $large);
        self::assertSame('next', $this->inTask(static fn(): ?string => Await::polled($call->next())));
        self::assertGreaterThanOrEqual(3 << 20, $this->credited($server, 1));
    }

    public function testACallThatNobodyReadsIsPausedAndTheOthersGoOn(): void
    {
        $server = new GrpcServer();
        $unread = $server->client->call('/Service/Watch', []);
        $read = $server->client->call('/Service/Watch', []);
        $server->respond(1, ...array_fill(0, 65, str_repeat('x', 100)));
        $paused = $this->credited($server, 1);
        $server->message(1, str_repeat('y', 100));
        self::assertSame($paused, $this->credited($server, 1), 'Full inbox must not receive more flow-control credit');

        $server->respond(3, 'hello');
        self::assertSame('hello', $this->inTask(static fn(): ?string => Await::polled($read->next())));

        $this->inTask(static function () use ($unread): void {
            for ($i = 0; $i < 66; $i++) {
                Await::polled($unread->next());
            }
        });
        self::assertSame(66 * 105, $this->credited($server, 1), 'Reading should restore flow-control credit');
    }

    /** A file never pauses either: each read returns more until its end. */
    public function testAServerThatNeverPausesDoesNotHoldUpTheReader(): void
    {
        $file = self::fileWith(str_repeat('x', 8 << 20));
        $socket = new FrameSocket($file, 'sidecar:50001');
        $socket->receive();

        self::assertLessThan(2 << 20, ftell($file));
        self::assertTrue($socket->wait(0.0)[0], 'The rest must be read without waiting for more');
    }

    public function testAServerThatDoesNotReadItsAnswersLosesTheConnection(): void
    {
        [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: self::fail('No socket pair');
        $client = new Connection($ours, new Endpoint('sidecar', 50001));
        fwrite($theirs, Frame::encode(Frame::SETTINGS, 0, 0, ''));
        $client->tick();
        $pings = str_repeat(Frame::encode(Frame::PING, 0, 0, '12345678'), 1_000);
        for ($sent = 0; $sent < 200 && $client->acceptsCalls(); $sent++) {
            fwrite($theirs, $pings);
            $client->tick();
        }

        self::assertFalse($client->acceptsCalls());
        $this->expectException(MalformedMessage::class);
        $client->closing()->wait();
    }

    public function testAServerThatIgnoresTheWindowOfACallLosesTheConnection(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->respond(1, ...array_fill(0, 65, 'x'));
        for ($sent = 0; $sent < 80 && $server->client->acceptsCalls(); $sent++) {
            $server->message(1, str_repeat('y', 16_379));
        }

        self::assertFalse($server->client->acceptsCalls());
        $this->expectException(MalformedMessage::class);
        $this->inTask(static fn(): null => Await::polled($call->ended()));
    }

    public function testNoMoreIsSentThanTheServerAllows(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Upload', []);
        $message = random_bytes(100_000);
        $call->send($message);
        $call->finish();
        $this->settle();
        self::assertArrayNotHasKey(1, $server->messages, 'Initial HTTP/2 window holds 65,535 bytes');

        $server->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', 1 << 20));
        $this->settle();
        self::assertArrayNotHasKey(1, $server->messages, 'Stream flow-control window is still closed');

        // A larger initial window also widens the calls that are open
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 4, 1 << 20));
        $this->settle();
        self::assertTrue($server->messages[1] === [$message]);
        self::assertArrayHasKey(1, $server->finished);
    }

    public function testLargeBufferedMessagesWithholdCreditUntilRead(): void
    {
        $server = new GrpcServer();
        $stream = $server->client->call('/Service/Read', []);
        $large = str_repeat('x', 2 << 20);
        $server->respond(1, $large, $large);
        $before = $this->credited($server, 1);
        self::assertGreaterThan(2 << 20, $before);
        $server->message(1, 'small');
        self::assertSame($before, $this->credited($server, 1));
        self::assertTrue($stream->next()->wait() === $large);
        self::assertSame((2 * strlen($large)) + strlen('small') + 15, $this->credited($server, 1));
    }

    public function testDataOfACancelledCallIsCreditedToTheConnection(): void
    {
        $server = new GrpcServer();
        $cancelled = $server->client->call('/Service/Watch', []);
        $cancelled->cancel();
        $before = $this->credited($server, 0);
        for ($sent = 0; $sent <= (4 << 20); $sent += 16_384) {
            $server->write(Frame::DATA, 0, 1, str_repeat('x', 16_384));
        }

        self::assertSame((4 << 20) + 16_384, $this->credited($server, 0) - $before);
    }

    public function testAMessageLargerThanTheSocketBufferIsSentWhole(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', 8 << 20));
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 4, 8 << 20));
        $message = random_bytes(2 << 20);
        $call = $server->client->call('/Service/Upload', []);
        $call->send($message);
        $call->finish();
        self::assertArrayNotHasKey(1, $server->messages, 'The socket accepts only a part at once');
        for ($round = 0; $round < 100 && !array_key_exists(1, $server->finished); $round++) {
            $server->client->tick();
            $this->readAll($server);
        }

        self::assertTrue($server->messages[1] === [$message]);
    }

    public function testASmallerWindowIsPaidOffBeforeMoreIsSent(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', 1 << 20));
        $call = $server->client->call('/Service/Upload', []);
        $call->send(str_repeat('x', 65_535 - 5));
        // The call has used 65,535 bytes, so the new window is 65,435 bytes in debt
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 4, 100));
        $call->send('next');
        $this->readAll($server);
        self::assertCount(1, $server->messages[1]);

        $server->write(Frame::WINDOW_UPDATE, 0, 1, pack('N', 65_435 + 8));
        $this->settle();
        self::assertCount(1, $server->messages[1], 'One byte is still missing');
        $server->write(Frame::WINDOW_UPDATE, 0, 1, pack('N', 1));
        $this->settle();
        self::assertSame('next', $server->messages[1][1]);
    }

    public function testFramesAreAsLargeAsTheServerAllows(): void
    {
        [$client, $socket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: self::fail();
        $connection = new Connection($client, new Endpoint('sidecar', 50001));
        fwrite($socket, Frame::encode(Frame::SETTINGS, 0, 0, pack('nN', 5, 20_000)));
        $connection->tick();
        $call = $connection->call('/Service/Upload', []);
        fread($socket, 1 << 20);
        $call->send(str_repeat('x', 19_995 + 100));

        self::assertSame(
            Frame::encode(Frame::DATA, 0, 1, "\0" . pack('N', 20_095) . str_repeat('x', 19_995))
            . Frame::encode(Frame::DATA, 0, 1, str_repeat('x', 100)),
            stream_get_contents($socket, 9 + 20_000 + 9 + 100),
        );
        $connection->close();
    }

    /** The server reads 8 KiB at once from a socket pair. */
    private function readAll(GrpcServer $server): void
    {
        for ($read = 0; $read < 100; $read++) {
            $server->tick();
        }
    }

    private function credited(GrpcServer $server, int $stream): int
    {
        $this->settle();
        $credits = array_filter(
            $server->control,
            static fn(Frame $frame): bool => $frame->type === Frame::WINDOW_UPDATE && $frame->stream === $stream,
        );

        return array_sum(array_map(static fn(Frame $frame): int => $frame->number(), $credits));
    }
}
