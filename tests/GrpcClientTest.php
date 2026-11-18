<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Client\DaprGrpcClient;
use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Client\Grpc\RpcInvoker;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Proto\Runtime\V1\GetStateRequest;
use Dapr\Proto\Runtime\V1\GetStateResponse;
use Dapr\Proto\Runtime\V1\PublishEventRequest;
use Dapr\Proto\Runtime\V1\SaveStateRequest;
use Google\Protobuf\GPBEmpty;
use Google\Protobuf\Internal\Message;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use PHPUnit\Framework\TestCase;

final class GrpcClientTest extends TestCase
{
    public function testShortcutsPreserveBytesAndComponentMetadata(): void
    {
        $rpc = new class implements RpcInvoker {
            /** @var list<array{string, Message}> */
            public array $calls = [];

            public function unary(
                string $method,
                Message $request,
                string $responseType,
                array $metadata = [],
            ): PromiseInterface {
                $this->calls[] = [$method, $request];
                return new FulfilledPromise(
                    $responseType === GetStateResponse::class
                        ? new GetStateResponse([
                            'data' => "\x00\xffbytes",
                            'etag' => 'revision-2',
                            'metadata' => ['source' => 'redis'],
                        ])
                        : new $responseType(),
                );
            }
        };
        $client = new DaprGrpcClient($rpc);
        $client->storeState('store', 'key', "\x00\xffbytes", ['ttlInSeconds' => '5']);
        $response = $client->loadState('store', 'key', ['consistency' => 'strong']);
        $client->publish('events', 'topic', "\x00\xffbytes", 'application/octet-stream', ['rawPayload' => 'true']);

        self::assertSame("\x00\xffbytes", $response->getData());
        self::assertSame('revision-2', $response->getEtag());
        self::assertSame('redis', $response->getMetadata()['source']);
        self::assertSame('/dapr.proto.runtime.v1.Dapr/SaveState', $rpc->calls[0][0]);
        $save = $rpc->calls[0][1];
        self::assertInstanceOf(SaveStateRequest::class, $save);
        self::assertSame('store', $save->getStoreName());
        self::assertSame("\x00\xffbytes", $save->getStates()[0]->getValue());
        self::assertSame('5', $save->getStates()[0]->getMetadata()['ttlInSeconds']);
        $load = $rpc->calls[1][1];
        self::assertInstanceOf(GetStateRequest::class, $load);
        self::assertSame('strong', $load->getMetadata()['consistency']);
        $publish = $rpc->calls[2][1];
        self::assertInstanceOf(PublishEventRequest::class, $publish);
        self::assertSame("\x00\xffbytes", $publish->getData());
        self::assertSame('application/octet-stream', $publish->getDataContentType());
        self::assertSame('true', $publish->getMetadata()['rawPayload']);
    }

    public function testSyncAndAsyncExposeTheSameSdkFailure(): void
    {
        $rpc = new class implements RpcInvoker {
            public function unary(
                string $method,
                Message $request,
                string $responseType,
                array $metadata = [],
            ): PromiseInterface {
                return new RejectedPromise(new GrpcException(7, 'permission denied'));
            }
        };
        $client = new DaprGrpcClient($rpc);
        foreach ([false, true] as $async) {
            try {
                if ($async) {
                    $client->loadStateAsync('store', 'key')->wait();
                } else {
                    $client->loadState('store', 'key');
                }
                self::fail('The sidecar failure must reach callers.');
            } catch (GrpcException $error) {
                self::assertSame(7, $error->grpcStatus);
                self::assertNull($error->getStatusCode());
            }
        }
    }

    public function testStatusPreservesRichBinaryTrailers(): void
    {
        try {
            GrpcConnection::assertStatus((object) [
                'code' => 16,
                'details' => 'invalid dapr-api-token',
                'metadata' => ['grpc-status-details-bin' => ["\x00\xff"]],
            ]);
            self::fail('Unauthenticated status must fail.');
        } catch (GrpcException $error) {
            self::assertSame(16, $error->grpcStatus);
            self::assertSame('invalid dapr-api-token', $error->details);
            self::assertSame(["\x00\xff"], $error->metadata['grpc-status-details-bin']);
        }
    }

    public function testHttpOnlyInstallHasUsefulGrpcDependencyError(): void
    {
        if (extension_loaded('grpc')) {
            self::markTestSkipped('This assertion covers HTTP-only installations.');
        }
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('ext-grpc, grpc/grpc and google/protobuf');
        new GrpcConnection();
    }
}
