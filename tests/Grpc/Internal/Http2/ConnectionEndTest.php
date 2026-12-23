<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Tests\Mocks\GrpcServer;
use ReflectionProperty;

final class ConnectionEndTest extends ConnectionTestCase
{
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

    public function testAGoodbyeRefusesQueuedCalls(): void
    {
        $server = new GrpcServer();
        $server->write(Frame::SETTINGS, 0, 0, pack('nN', 3, 1));
        $taken = $server->client->call('/Service/Watch', []);
        $queued = $server->client->call('/Service/Watch', []);
        $server->write(Frame::GOAWAY, 0, 0, pack('NN', 0x7FFF_FFFF, 0));
        $server->end(1);

        self::assertNull($taken->next()->wait());
        self::assertNull($server->client->closing()->wait());
        $this->settle();
        self::assertSame([1], array_keys($server->headers));
        $this->expectException(ConnectionFailed::class);
        $queued->next()->wait();
    }

    public function testAConnectionThatCannotBeWrittenToIsLost(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $server->close();
        $call->send('nobody reads this');

        self::assertTrue($server->client->acceptsCalls(), 'What the sidecar sent last has to be read first');
        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('The sidecar closed the gRPC connection');
        $call->next()->wait();
    }

    public function testClosingAConnectionEndsItsCallsAndRefusesNewOnes(): void
    {
        $server = new GrpcServer();
        $call = $server->client->call('/Service/Watch', []);
        $closing = $server->client->closing();
        $server->client->close();
        $server->client->close();
        $server->client->tick();

        foreach ([$call->next(), $closing] as $promise) {
            try {
                $promise->wait();
                self::fail('The connection must be closed');
            } catch (SidecarUnavailable $closed) {
                self::assertSame('The gRPC connection was closed', $closed->getMessage());
            }
        }
        $this->expectException(ConnectionFailed::class);
        $server->client->call('/Service/Watch', []);
    }

    public function testAConnectionWithoutStreamNumbersLeftFinishesItsCalls(): void
    {
        $server = new GrpcServer();
        $streams = new ReflectionProperty($server->client, 'streams')->getValue($server->client);
        new ReflectionProperty($streams, 'nextId')->setValue($streams, 0x7FFF_FFFF);
        $last = $server->client->call('/Service/Watch', []);

        self::assertTrue($server->client->isDraining());
        self::assertNull($server->client->closing()->wait());
        $server->respond(0x7FFF_FFFF, 'one');
        self::assertSame('one', $last->next()->wait());
    }
}
