<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Dapr\Tests\Mocks\GrpcListener;
use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Tests\Mocks\GrpcServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class ConnectionTest extends ConnectionTestCase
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

    public function testAnswersThatArrivedBeforeTheServerClosedAreKept(): void
    {
        $large = str_repeat('x', 600_000);
        $answers = Frame::encode(Frame::SETTINGS, 0, 0, '');
        foreach ([1, 3, 5] as $stream) {
            foreach (str_split("\x00" . pack('N', strlen($large)) . $large, 16_384) as $chunk) {
                $answers .= Frame::encode(Frame::DATA, 0, $stream, $chunk);
            }
            $end = GrpcServer::block(['grpc-status' => '0']);
            $answers .= Frame::encode(Frame::HEADERS, Frame::END_HEADERS | Frame::END_STREAM, $stream, $end);
        }
        // Writing to a file opened for reading fails, as it does once the server has closed the connection
        $client = new Connection(self::fileWith($answers), new Endpoint('sidecar', 50001));
        $calls = array_map(static fn(): mixed => $client->call('/Service/Read', []), [1, 3, 5]);

        foreach ($calls as $call) {
            self::assertTrue($call->next()->wait() === $large);
        }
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
                self::assertStringContainsString("HTTP status {$http}", $failure->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string, GrpcStatus}> */
    public static function httpStatuses(): iterable
    {
        yield '400 bad request' => ['400', GrpcStatus::INTERNAL];
        yield '401 missing token' => ['401', GrpcStatus::UNAUTHENTICATED];
        yield '403 not for this app' => ['403', GrpcStatus::PERMISSION_DENIED];
        yield '404 unknown path' => ['404', GrpcStatus::UNIMPLEMENTED];
        yield '429 too many requests' => ['429', GrpcStatus::UNAVAILABLE];
        yield '502 bad gateway' => ['502', GrpcStatus::UNAVAILABLE];
        yield '503 unavailable' => ['503', GrpcStatus::UNAVAILABLE];
        yield '504 gateway timeout' => ['504', GrpcStatus::UNAVAILABLE];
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

    /**
     * @param Closure(GrpcServer): void $answer
     */
    #[DataProvider('brokenAnswers')]
    public function testAnAnswerThatIsNoGrpcFailsTheCall(Closure $answer, string $message): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $answer($server);

        $this->expectException(DaprException::class);
        $this->expectExceptionMessage($message);
        $this->inTask(static fn(): ?string => Await::polled($call->next()));
    }

    /** @return iterable<string, array{Closure(GrpcServer): void, string}> */
    public static function brokenAnswers(): iterable
    {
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
        yield 'padding without content' => [
            static fn(GrpcServer $server) => $server->write(Frame::DATA, 0x8, 1, "\x09x"),
            'padding',
        ];
    }

    #[TestWith([false], 'direct')]
    #[TestWith([true], 'through the relay of a worker')]
    public function testAPortThatSpeaksAnotherProtocolIsNamed(bool $isRelayed): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $endpoint = Endpoint::parse((string) stream_socket_get_name($socket, false));
        $connection = $isRelayed ? Connection::openRelayed($endpoint, 1.0) : Connection::open($endpoint, 1.0);
        $call = $connection->call('/Service/Get', []);
        $peer = stream_socket_accept($socket, 1);
        self::assertIsResource($peer);
        fwrite($peer, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");

        $this->expectException(MalformedMessage::class);
        $this->expectExceptionMessage('DAPR_GRPC_PORT');
        $call->next()->wait();
    }

    /**
     * The confirmation of an event may be the last thing that a worker sends.
     */
    #[TestWith([false], 'direct')]
    #[TestWith([true], 'through the relay of a worker')]
    public function testWhatWasSentBeforeTheConnectionIsClosedStillArrives(bool $isRelayed): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $endpoint = Endpoint::parse((string) stream_socket_get_name($socket, false));
        $connection = $isRelayed ? Connection::openRelayed($endpoint, 1.0) : Connection::open($endpoint, 1.0);

        $connection->call('/Service/Confirm', [])->send('confirmed');
        $connection->close();

        $peer = stream_socket_accept($socket, 1);
        self::assertIsResource($peer);
        self::assertStringEndsWith('confirmed', (string) stream_get_contents($peer));
    }

    /** The relay of a worker writes its own frames between those of the worker. */
    public function testALargeMessageAndTheAnswersToPingsDoNotMixInTheRelay(): void
    {
        $message = random_bytes(600_000);
        $listener = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path, string $bytes): void {
            $server->respond($stream, $bytes);
            $server->end($stream);
        });
        $connection = Connection::openRelayed(new Endpoint('127.0.0.1', $listener->port), 5.0);

        [$answer] = Concurrent::all(
            static fn(): string => new Channel($connection)->send('/Service/Echo', $message),
            static function () use ($listener): void {
                while ($listener->connections === []) {
                    Concurrent::delay(0.001);
                }
                $listener->connections[0]->write(Frame::SETTINGS, 0, 0, pack('nN', 4, 8 << 20));
                $listener->connections[0]->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', 8 << 20));
                for ($ping = 0; $ping < 50; $ping++) {
                    $listener->connections[0]->write(Frame::PING, 0, 0, sprintf('%08d', $ping));
                    Concurrent::delay(0.001);
                }
            },
        );
        $this->settle();

        self::assertTrue($answer === $message);
        $answers = array_filter($listener->connections[0]->control, static fn(Frame $frame): bool => $frame->type === Frame::PING);
        self::assertSame(array_map(static fn(int $ping): string => sprintf('%08d', $ping), range(0, 49)), array_column($answers, 'payload'));
        $connection->close();
    }

    #[TestWith([false], 'direct')]
    #[TestWith([true], 'through the relay of a worker')]
    public function testAnUnreachablePortIsAFailedConnection(bool $isRelayed): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $endpoint = Endpoint::parse((string) stream_socket_get_name($socket, false));
        fclose($socket);

        $this->expectException(ConnectionFailed::class);
        $this->expectExceptionMessageMatches('/gRPC port could not be reached: .*refused/');
        $isRelayed ? Connection::openRelayed($endpoint, 1.0) : Connection::open($endpoint, 1.0);
    }

    #[TestWith([true])]
    #[TestWith([false])]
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

    public function testWhatTheProtocolAllowsInBetweenDoesNotEndTheCall(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->write(Frame::HEADERS, Frame::END_HEADERS, 1, GrpcServer::block([':status' => '103']));
        $server->write(0x20, 0xFF, 1, 'a frame of an unknown type');
        $server->respond(1, 'one');

        self::assertSame('one', $call->next()->wait());
    }

    public function testARefusedCallDoesNotCountAsServed(): void
    {
        $server = new GrpcServer();
        $server->client->call('/Service/Refused', []);
        $server->client->call('/Service/Watch', []);
        $server->end(1, 14, 'not ready');
        self::assertFalse($server->client->hasAnswered());

        $server->respond(3);
        self::assertTrue($server->client->hasAnswered());
    }

    public function testAnAnswerThatArrivedInTimeCountsEvenIfItIsReadLate(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Get', [], 0.05);
        $server->close(
            Frame::encode(Frame::HEADERS, Frame::END_HEADERS, 1, GrpcServer::block([':status' => '200']))
            . Frame::encode(Frame::DATA, 0, 1, "\0\0\0\0\3one")
            . Frame::encode(Frame::HEADERS, 5, 1, GrpcServer::block(['grpc-status' => '0'])),
        );
        usleep(60_000);

        self::assertSame('one', $call->next()->wait());
        self::assertNull($call->next()->wait());
    }
}
