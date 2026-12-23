<?php

declare(strict_types=1);

use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\Http2\HeaderDecoder;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Mocks\GrpcServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// @mago-expect lint:too-many-methods — one test per rule of the protocol
class GrpcConnectionTest extends TestCase
{
    public function testAUnaryCallSendsItsHeadersAndReturnsTheMessage(): void
    {
        $server = new GrpcServer(static function (GrpcServer $server, int $stream, string $_, string $message): void {
            $server->respond($stream, $message);
            $server->end($stream);
        });
        $channel = new Channel($server->client, 'secret');

        self::assertSame("\x00ü", $this->inTask(static fn(): string => $channel->send('/Service/Echo', "\x00ü", 1.5)));
        self::assertSame(
            [
                ':method' => 'POST',
                ':scheme' => 'http',
                ':path' => '/Service/Echo',
                ':authority' => 'sidecar:50001',
                'content-type' => 'application/grpc',
                'te' => 'trailers',
                'user-agent' => 'DaprPHPSDK/v2.0',
                'grpc-timeout' => '1500m',
                'dapr-api-token' => 'secret',
            ],
            $server->headers[1],
        );
        self::assertArrayHasKey(1, $server->finished);
    }

    public function testAnErrorStatusCarriesItsCodeAndMessage(): void
    {
        $server = new GrpcServer(static function (GrpcServer $server, int $stream): void {
            $server->end($stream, 5, 'no such instance: ü');
        });

        try {
            $this->inTask(static fn(): string => new Channel($server->client)->send('/Service/Get', ''));
            self::fail('The call must fail');
        } catch (GrpcException $failure) {
            self::assertSame(GrpcStatus::NOT_FOUND, $failure->status);
            self::assertSame('NOT_FOUND: no such instance: ü', $failure->getMessage());
            self::assertSame('NOT_FOUND', $failure->getDaprErrorCode());
        }
    }

    /**
     * libcurl misses this end, unless the server resets the stream as well.
     */
    public function testTheServerMayEndATwoWayCallFirst(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Chat', []);
        $call->send('hello');
        $server->respond(1, 'one', 'two');
        $server->end(1);

        self::assertSame(['one', 'two', null, null], $this->inTask(static fn(): array => [
            Await::polled($call->next()),
            Await::polled($call->next()),
            Await::polled($call->next()),
            Await::polled($call->next()),
        ]));
        self::assertSame(0, $server->client->inFlight());
    }

    public function testMessagesBeforeAFailureAreStillDelivered(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->respond(1, 'one');
        $server->end(1, 13, 'broken');

        self::assertSame('one', $this->inTask(static fn(): ?string => Await::polled($call->next())));
        $this->expectException(GrpcException::class);
        $this->inTask(static fn(): ?string => Await::polled($call->next()));
    }

    public function testReadersThatWereReleasedAreForgotten(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        for ($read = 0; $read < 100; $read++) {
            $call->next()->resolve(null);
        }
        $waiting = $call->next();

        self::assertCount(1, new ReflectionProperty($call, 'readers')->getValue($call));
        $server->respond(1, 'one');
        self::assertSame('one', $this->inTask(static fn(): ?string => Await::polled($waiting)));
    }

    public function testCallsShareTheConnection(): void
    {
        $waiting = null;
        $server = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use (&$waiting): void {
            // Respond to the first call only after the second arrives.
            foreach ($path === '/Service/Slow' ? [] : [$stream, $waiting] as $answered) {
                $server->respond($answered, "to {$answered}");
                $server->end($answered);
            }
            $waiting = $stream;
        });
        $channel = new Channel($server->client);

        self::assertSame(['to 1', 'to 3'], Concurrent::all(
            static fn(): string => $channel->send('/Service/Slow', ''),
            static fn(): string => $channel->send('/Service/Fast', ''),
        ));
    }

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

    public function testPingsAndSettingsAreAnswered(): void
    {
        $server = new GrpcServer();
        $server->client->call('/Service/Watch', []);
        $server->write(Frame::PING, 0, 0, '12345678');
        $server->write(Frame::PING, Frame::ACK, 0, 'not mine');
        $this->settle();

        $answers = array_filter($server->control, static fn(Frame $frame): bool => $frame->has(Frame::ACK));
        self::assertSame(
            [[Frame::SETTINGS, ''], [Frame::PING, '12345678']],
            array_values(array_map(static fn(Frame $frame): array => [$frame->type, $frame->payload], $answers)),
        );
    }

    public function testACancelledCallIsResetAndEndsQuietly(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $waiting = $call->next();
        $call->cancel();
        $call->cancel();
        $server->respond(1, 'too late');
        $this->settle();

        self::assertNull($waiting->wait());
        self::assertNull($call->next()->wait());
        $resets = array_filter($server->control, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertCount(1, $resets);
        self::assertSame(Frame::CANCEL, array_first($resets)?->number());
    }

    public function testACallIsResetWhenItsTaskIsCancelled(): void
    {
        $server = new GrpcServer();
        try {
            Concurrent::all(
                static fn(): string => new Channel($server->client)->send('/Service/Slow', ''),
                static fn(): never => throw new \DomainException('the other task failed'),
            );
            self::fail('The failure must be thrown');
        } catch (\Throwable) {
            $this->settle();
        }

        self::assertSame(0, $server->client->inFlight());
        self::assertSame([Frame::RST_STREAM], array_values(array_filter(
            array_column($server->control, 'type'),
            static fn(int $type): bool => $type === Frame::RST_STREAM,
        )));
    }

    #[DataProvider('httpStatuses')]
    public function testTheStatusOfAProxyIsTranslated(string $http, GrpcStatus $status): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->write(Frame::HEADERS, 5, 1, GrpcServer::block([':status' => $http]));
        $withPage = $server->client->call('/Service/Watch', []);
        $server->write(Frame::HEADERS, Frame::END_HEADERS, 3, GrpcServer::block([':status' => $http]));
        $server->write(Frame::DATA, Frame::END_STREAM, 3, "{$http} from the proxy");

        foreach ([$call, $withPage] as $answered) {
            try {
                $this->inTask(static fn(): ?string => Await::polled($answered->next()));
                self::fail('The call must fail');
            } catch (GrpcException $failure) {
                self::assertSame($status, $failure->status);
            }
        }
    }

    /** @return iterable<string, array{string, GrpcStatus}> */
    public static function httpStatuses(): iterable
    {
        yield '401 missing token' => ['401', GrpcStatus::UNAUTHENTICATED];
        yield '404 unknown path' => ['404', GrpcStatus::UNIMPLEMENTED];
        yield '503 unavailable' => ['503', GrpcStatus::UNAVAILABLE];
        yield '302 other status' => ['302', GrpcStatus::UNKNOWN];
    }

    public function testAHostEventLoopIsNotHeldUp(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $this->settle();
        $round = static function () use ($server): float {
            $began = hrtime(true);
            for ($tick = 0; $tick < 10; $tick++) {
                $server->client->tick();
            }

            return (hrtime(true) - $began) / 1e9;
        };
        $scheduler = \Dapr\Concurrency\Internal\Scheduler::get();
        $scheduler->setWaiter(static function (): void {});
        try {
            $hosted = $round();
        } finally {
            $scheduler->setWaiter(null);
        }

        self::assertGreaterThan(0.15, $round(), 'on its own, a quiet connection waits instead of spinning');
        self::assertLessThan(0.05, $hosted);
        $call->cancel();
    }

    public function testACallThatTakesTooLongIsGivenUp(): void
    {
        $server = new GrpcServer();

        try {
            $this->inTask(static fn(): string => new Channel($server->client)->send('/Service/Slow', '', 0.05));
            self::fail('Expected call to time out');
        } catch (SidecarUnavailable $unknown) {
            self::assertStringContainsString('in time', $unknown->getMessage());
        }
        self::assertSame(0, $server->client->inFlight());
    }

    public function testACallThatIsResetHasNoAnswer(): void
    {
        $server = new GrpcServer(static fn(GrpcServer $server, int $stream) => $server->write(
            Frame::RST_STREAM,
            0,
            $stream,
            pack('N', 7),
        ));

        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('reset without an answer');
        $this->inTask(static fn(): string => new Channel($server->client)->send('/Service/Reset', ''));
    }

    public function testAShutdownRefusesOnlyTheCallsTheServerDidNotTake(): void
    {
        $server = new GrpcServer();
        $taken = $server->client->call('/Service/Watch', []);
        $refused = $server->client->call('/Service/Watch', []);
        $server->write(Frame::GOAWAY, 0, 0, pack('NN', 1, 0));
        $server->respond(1, 'still here');

        self::assertSame('still here', $this->inTask(static fn(): ?string => Await::polled($taken->next())));
        foreach ([static fn() => Await::polled($refused->next()), static fn() => $server->client->call('/x', [])] as $call) {
            try {
                $this->inTask($call);
                self::fail('Expected call to be rejected');
            } catch (ConnectionFailed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAGoodbyeIsReadEvenWhenNothingCanBeSentAnyMore(): void
    {
        $server = new GrpcServer();
        $this->settle();
        // Queue more bytes than the socket buffer accepts so unsent data remains when the server closes.
        $call = $server->client->call('/Service/Large', []);
        $call->send(str_repeat('x', 60_000));
        $server->raw(Frame::encode(Frame::WINDOW_UPDATE, 0, 0, pack('N', 8 << 20)));
        $server->raw(Frame::encode(Frame::WINDOW_UPDATE, 0, 1, pack('N', 8 << 20)));
        $call->send(str_repeat('x', 8 << 20));
        $server->close(Frame::encode(Frame::GOAWAY, 0, 0, pack('NN', 0, 0)));
        for ($tick = 0; $tick < 5; $tick++) {
            $server->client->tick();
        }

        self::assertTrue($server->client->isDraining());
        $this->expectException(ConnectionFailed::class);
        $call->next()->wait();
    }

    public function testALostConnectionFailsEveryCall(): void
    {
        $server = new GrpcServer();
        $first = $server->client->call('/Service/Watch', []);
        $second = $server->client->call('/Service/Watch', []);
        $server->close();

        foreach ([$first, $second] as $call) {
            try {
                // Outside a task, the call blocks and drives the connection itself
                $call->next()->wait();
                self::fail('The call must fail');
            } catch (SidecarUnavailable $lost) {
                self::assertNotInstanceOf(
                    ConnectionFailed::class,
                    $lost,
                    'Lost connection may have been served and must not throw ConnectionFailed',
                );
            }
        }
    }

    /**
     * @param Closure(GrpcServer): void $answer
     */
    #[DataProvider('brokenAnswers')]
    public function testAnAnswerThatIsNoGrpcFailsTheCall(Closure $answer, string $message): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $answer($server);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $this->expectExceptionMessage($message);
        $this->inTask(static fn(): ?string => Await::polled($call->next()));
    }

    /** @return iterable<string, array{Closure(GrpcServer): void, string}> */
    public static function brokenAnswers(): iterable
    {
        yield 'HTTP 404 response' => [
            static fn(GrpcServer $server) => $server->write(Frame::HEADERS, 5, 1, GrpcServer::block([':status' => '404'])),
            'HTTP status 404',
        ];
        yield 'end of stream without gRPC status' => [
            static fn(GrpcServer $server) => $server->write(Frame::DATA, Frame::END_STREAM, 1, ''),
            'without a status',
        ];
        yield 'RST_STREAM' => [
            static fn(GrpcServer $server) => $server->write(Frame::RST_STREAM, 0, 1, pack('N', 2)),
            'HTTP/2 error 2',
        ];
        yield 'compressed gRPC message' => [
            static fn(GrpcServer $server) => $server->write(Frame::DATA, 0, 1, "\x01" . pack('N', 1) . 'x'),
            'compressed',
        ];
        yield 'invalid HPACK header block' => [
            static fn(GrpcServer $server) => $server->write(Frame::HEADERS, 5, 1, "\xFF\xFF\xFF\xFF\xFF\xFF"),
            'HPACK integer exceeds maximum length',
        ];
        yield 'non-gRPC HTML response' => [
            static function (GrpcServer $server): void {
                $server->write(Frame::HEADERS, Frame::END_HEADERS, 1, GrpcServer::block([':status' => '200', 'content-type' => 'text/html']));
                $server->write(Frame::DATA, Frame::END_STREAM, 1, 'Sign in');
            },
            'UNKNOWN: Non-gRPC response',
        ];
        yield 'non-numeric gRPC status' => [
            static fn(GrpcServer $server) => $server->write(Frame::HEADERS, 5, 1, GrpcServer::block([':status' => '200', 'grpc-status' => 'bad'])),
            'UNKNOWN',
        ];
        yield 'continuation frame for a different stream' => [
            static function (GrpcServer $server): void {
                $server->write(Frame::HEADERS, Frame::END_STREAM, 1, GrpcServer::block([':status' => '200']));
                $server->write(Frame::CONTINUATION, Frame::END_HEADERS, 3, GrpcServer::block(['grpc-status' => '0']));
            },
            'Unexpected frame interleaved in header block',
        ];
        yield 'interrupted header block' => [
            static function (GrpcServer $server): void {
                $server->write(Frame::HEADERS, 0, 1, GrpcServer::block([':status' => '200']));
                $server->write(Frame::PING, 0, 0, '12345678');
            },
            'Unexpected frame interleaved in header block',
        ];
        yield 'padding without content' => [
            static fn(GrpcServer $server) => $server->write(Frame::DATA, 0x8, 1, "\x09x"),
            'padding',
        ];
    }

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

    public function testAPortThatSpeaksAnotherProtocolIsNamed(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $endpoint = Endpoint::parse((string) stream_socket_get_name($socket, false));
        $connection = Connection::open($endpoint, 1.0);
        $call = $connection->call('/Service/Get', []);
        $peer = stream_socket_accept($socket, 1);
        self::assertIsResource($peer);
        fwrite($peer, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");

        $this->expectException(MalformedMessage::class);
        $this->expectExceptionMessage('DAPR_GRPC_PORT');
        $call->next()->wait();
    }

    public function testAnUnreachablePortIsAFailedConnection(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $endpoint = Endpoint::parse((string) stream_socket_get_name($socket, false));
        fclose($socket);

        $this->expectException(ConnectionFailed::class);
        Connection::open($endpoint, 1.0);
    }

    #[DataProvider('endpoints')]
    public function testEndpointsHaveTheFormsOfEveryDaprSdk(string $endpoint, string $host, int $port, bool $tls): void
    {
        self::assertEquals(new Endpoint($host, $port, $tls), Endpoint::parse($endpoint));
    }

    /** @return iterable<array{string, string, int, bool}> */
    public static function endpoints(): iterable
    {
        yield ['localhost:50001', 'localhost', 50001, false];
        yield ['http://localhost:50001', 'localhost', 50001, false];
        yield ['http://dapr.example.com', 'dapr.example.com', 443, false];
        yield ['HtTpS://dapr.example.com', 'dapr.example.com', 443, true];
        yield ['grpcs://sidecar:50001', 'sidecar', 50001, true];
        yield ['https://dapr.example.com', 'dapr.example.com', 443, true];
        yield ['https://dapr.example.com:8443', 'dapr.example.com', 8443, true];
        yield ['dns:sidecar:50001', 'sidecar', 50001, false];
        yield ['dns://1.1.1.1/sidecar:50001', 'sidecar', 50001, false];
        yield ['sidecar:443?tls=true', 'sidecar', 443, true];
        yield ['[::1]:50001', '[::1]', 50001, false];
    }

    public function testAnEndpointWithoutAHostIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Endpoint::parse('');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['unknown://host:50001'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['host:0'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['host:50001?tls=maybe'])]
    public function testInvalidEndpointsFailClosed(string $address): void
    {
        $this->expectException(InvalidArgumentException::class);
        Endpoint::parse($address);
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

    #[\PHPUnit\Framework\Attributes\TestWith(["\xff"])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\x00"])]
    public function testInvalidHuffmanPaddingIsRejected(string $bytes): void
    {
        $this->expectException(MalformedMessage::class);
        \Dapr\Grpc\Internal\Http2\HuffmanCode::decode($bytes);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testUnaryCallsRequireExactlyOneCompleteMessage(bool $partial): void
    {
        $server = new GrpcServer(static function (GrpcServer $server, int $stream) use ($partial): void {
            $server->respond($stream, 'first');
            $server->write(Frame::DATA, 0, $stream, $partial ? "\0\0" : pack('CN', 0, 0));
            $server->end($stream);
        });
        $this->expectException(GrpcException::class);
        $this->expectExceptionMessage('INTERNAL');
        $this->inTask(static fn() => new Channel($server->client)->send('/Service/Read', '', 1));
    }

    public function testLargeBufferedMessagesWithholdCreditUntilRead(): void
    {
        $server = new GrpcServer();
        $stream = $server->client->call('/Service/Read', []);
        $large = str_repeat('x', 2 << 20);
        $stream->receive(pack('CN', 0, strlen($large)) . $large, strlen($large) + 5);
        $before = $this->credited($server, 1);
        self::assertGreaterThan(0, $before);
        $stream->receive(pack('CN', 0, strlen($large)) . $large, strlen($large) + 5);
        self::assertSame($before, $this->credited($server, 1));
        self::assertSame($large, $stream->next()->wait());
        self::assertSame(2 * $before, $this->credited($server, 1));
    }

    private function inTask(Closure $call): mixed
    {
        return Concurrent::all($call)[0];
    }

    /** Lets both sides handle what has been sent. */
    private function settle(): void
    {
        for ($round = 0; $round < 5; $round++) {
            \Dapr\Concurrency\Internal\Scheduler::get()->pump();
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
