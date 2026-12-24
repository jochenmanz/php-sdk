<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\AnyValue;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\FakeSidecar;
use Dapr\Workflow\HistoryEvent;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Operations of the client that Dapr offers only over gRPC.
 */
class RpcHandlersTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private FakeSidecar $sidecar;

    private DaprClient $client;

    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->client = $this->sidecar->client();
    }

    public function testInstanceIdsAreFetchedPageByPageWhileIterating(): void
    {
        $pages = [
            ['instanceIds' => ['refund-1', 'order-1', 'refund-2', 'order-2'], 'continuationToken' => '2'],
            ['instanceIds' => ['order-3']],
        ];
        $rpc = new class($pages) implements \Dapr\Client\Internal\Transport\RpcTransport {
            /** @var list<array<string, mixed>> */
            public array $requests = [];

            public function __construct(
                private array $pages,
            ) {}

            #[\Override]
            public function call(string $method, array $request): array
            {
                $this->requests[] = array_filter($request, static fn(mixed $value): bool => $value !== null);

                return array_shift($this->pages);
            }
        };
        $ids = DaprClient::over($this->sidecar, $rpc)->workflow->listInstanceIds('order-', 2);

        self::assertSame('order-1', $ids->current());
        self::assertCount(1, $rpc->requests, 'The second page must not be requested before it is needed');
        $ids->next();
        self::assertSame('order-2', $ids->current(), 'Dapr 1.19 returns IDs with other prefixes too');
        $ids->next();
        self::assertSame('order-3', $ids->current());
        $ids->next();
        self::assertFalse($ids->valid());
        self::assertSame([
            ['instanceIdPrefix' => 'order-', 'pageSize' => 2],
            ['instanceIdPrefix' => 'order-', 'pageSize' => 2, 'continuationToken' => '2'],
        ], $rpc->requests);
    }

    public function testARepeatedPageEndsTheListing(): void
    {
        $this->sidecar->respondToRpc('TaskHubSidecarService/ListInstanceIDs', ['instanceIds' => ['a'], 'continuationToken' => '1']);

        $this->expectException(MalformedResponse::class);
        iterator_to_array($this->client->workflow->listInstanceIds('other'));
    }

    #[TestWith([0])]
    #[TestWith([0x1_0000_0000])]
    public function testAnImpossiblePageSizeIsRejectedBeforeIterating(int $size): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->workflow->listInstanceIds(pageSize: $size);
    }

    public function testTheHistoryTellsWhatHappenedAndWhatCanBeRerun(): void
    {
        $at = static fn(int $second): array => ['seconds' => $second, 'nanos' => 250_000_999];
        $this->sidecar->respondToRpc('TaskHubSidecarService/GetInstanceHistory', ['events' => [
            ['eventId' => -1, 'timestamp' => $at(0), 'executionStarted' => ['name' => 'Checkout', 'input' => ['value' => '{"id":7}']]],
            ['eventId' => 1, 'timestamp' => $at(1), 'router' => ['sourceAppID' => 'shop'], 'taskScheduled' => ['name' => 'Charge', 'input' => ['value' => '7']]],
            ['eventId' => -1, 'timestamp' => $at(2), 'taskFailed' => [
                'taskScheduledId' => 1,
                'failureDetails' => ['errorType' => 'Declined', 'errorMessage' => 'no money'],
            ]],
            ['eventId' => -1, 'timestamp' => $at(3), 'timerFired' => ['timerId' => 2]],
            ['eventId' => -1, 'timestamp' => $at(4)],
            ['eventId' => 3, 'timestamp' => $at(5), 'executionCompleted' => ['result' => ['value' => '"done"']]],
        ]]);

        $history = $this->client->workflow->getHistory('checkout-7');

        self::assertSame(
            ['executionStarted', 'taskScheduled', 'taskFailed', 'timerFired', 'unknown', 'executionCompleted'],
            array_map(static fn(HistoryEvent $event): string => $event->type, $history),
        );
        [$started, $scheduled, $failed, $fired, , $completed] = $history;
        self::assertSame(['Checkout', ['id' => 7]], [$started->name, $started->getInput()]);
        self::assertSame('1970-01-01 00:00:01.250000', $scheduled->timestamp->format('Y-m-d H:i:s.u'));
        self::assertSame([1, 'Charge', 7], [$scheduled->id, $scheduled->name, $scheduled->getInput('int')]);
        self::assertSame([1, 'Declined: no money', null], [$failed->scheduledId, $failed->failure, $failed->name]);
        self::assertSame(2, $fired->scheduledId);
        self::assertSame('done', $completed->getResult());
        self::assertSame(
            [['method' => 'TaskHubSidecarService/GetInstanceHistory', 'request' => ['instanceId' => 'checkout-7']]],
            $this->sidecar->rpcs,
        );
    }

    public function testAPayloadThatIsNotJsonIsMalformed(): void
    {
        $this->expectException(MalformedResponse::class);
        new HistoryEvent(1, 'taskScheduled', new DateTimeImmutable(), input: '{')->getInput();
    }

    public function testARerunKeepsOrReplacesTheInput(): void
    {
        $this->sidecar->respondToRpc('TaskHubSidecarService/RerunWorkflowFromEvent', ['newInstanceID' => 'again']);

        self::assertSame('again', $this->client->workflow->rerun('checkout-7', 1));
        $this->client->workflow->rerunWithInput('checkout-7', 1, null, 'again');

        [$same, $replaced] = array_map(
            static fn(array $rpc): array => array_filter($rpc['request'], static fn(mixed $value): bool => $value !== null),
            $this->sidecar->rpcs,
        );
        self::assertSame(['sourceInstanceID' => 'checkout-7', 'eventID' => 1], $same);
        self::assertSame(['value' => 'null'], $replaced['input']);
        self::assertTrue($replaced['overwriteInput']);
        self::assertSame('again', $replaced['newInstanceID']);
    }

    #[TestWith([-1, null])]
    #[TestWith([0x1_0000_0001, null])]
    #[TestWith([1, '..'])]
    public function testARerunThatCannotWorkIsRejectedBeforeItIsSent(int $event, ?string $newId): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->client->workflow->rerun('checkout-7', $event, $newId);
        } finally {
            self::assertSame([], $this->sidecar->rpcs);
        }
    }

    public function testJobsAreListedAsTheHttpApiReturnsThem(): void
    {
        $data = new Codec()->encode('Value', ['struct_value' => ['fields' => ['format' => ['string_value' => 'pdf']]]]);
        $this->sidecar->respondToRpc('dapr.proto.runtime.v1.Dapr/ListJobs', ['jobs' => [
            [
                'name' => 'nightly',
                'schedule' => '@daily',
                'repeats' => 3,
                'due_time' => '10m',
                'ttl' => '1h',
                'data' => ['type_url' => 'type.googleapis.com/google.protobuf.Value', 'value' => $data],
                'failure_policy' => ['constant' => ['interval' => ['seconds' => 1, 'nanos' => 500_000_000], 'max_retries' => 3]],
            ],
            ['name' => 'plain', 'failure_policy' => ['drop' => []]],
        ]]);

        [$nightly, $plain] = $this->client->jobs->list();

        self::assertSame(['nightly', '@daily', 3, '10m', '1h'], [
            $nightly->name,
            $nightly->schedule,
            $nightly->repeats,
            $nightly->dueTime,
            $nightly->ttl,
        ]);
        self::assertSame(['format' => 'pdf'], $nightly->data);
        self::assertEquals(\Dapr\Client\JobFailurePolicy::constant('1.5s', 3), $nightly->failurePolicy);
        self::assertSame([null, null], [$plain->data, $plain->schedule]);
        self::assertEquals(\Dapr\Client\JobFailurePolicy::drop(), $plain->failurePolicy);
    }

    #[DataProvider('payloads')]
    public function testPayloadsAreReadAsJsonValues(string $type, string $bytes, mixed $expected): void
    {
        self::assertSame($expected, AnyValue::decode(['type_url' => $type, 'value' => $bytes]));
    }

    /** @return iterable<string, array{string, string, mixed}> */
    public static function payloads(): iterable
    {
        $value = static fn(array $value): string => new Codec()->encode('Value', $value);
        $type = 'type.googleapis.com/google.protobuf.Value';

        yield 'null' => [$type, $value(['null_value' => 0]), null];
        yield 'integer' => [$type, $value(['number_value' => 42.0]), 42];
        yield 'fraction' => [$type, $value(['number_value' => 1.5]), 1.5];
        yield 'number beyond the exact integers' => [$type, $value(['number_value' => 1e300]), 1e300];
        yield 'false' => [$type, $value(['bool_value' => false]), false];
        yield 'empty string' => [$type, $value(['string_value' => '']), ''];
        yield 'list' => [$type, $value(['list_value' => ['values' => [['bool_value' => true], ['number_value' => 2.0]]]]), [true, 2]];
        yield 'StringValue' => ['type.googleapis.com/google.protobuf.StringValue', new Codec()->encode('StringValue', ['value' => 'hi']), 'hi'];
        $wrapped = static fn(string $name, mixed $value): array => [
            "type.googleapis.com/google.protobuf.{$name}",
            new Codec()->encode($name, ['value' => $value]),
        ];
        yield 'BoolValue' => [...$wrapped('BoolValue', true), true];
        yield 'Int32Value' => [...$wrapped('Int32Value', -42), -42];
        yield 'Int64Value, a string in JSON' => [...$wrapped('Int64Value', 42), '42'];
        yield 'UInt64Value beyond PHP integers' => [...$wrapped('UInt64Value', -1), '18446744073709551615'];
        yield 'DoubleValue' => [...$wrapped('DoubleValue', 1.5), 1.5];
        yield 'BytesValue, base64 in JSON' => [...$wrapped('BytesValue', "\xFF"), '/w=='];
        $struct = new Codec()->encode('Struct', ['fields' => ['x' => ['bool_value' => true]]]);
        yield 'Struct' => ['type.googleapis.com/google.protobuf.Struct', $struct, ['x' => true]];
        yield 'JSON with a label' => ['dapr.io/schedule/jobpayload', '{"a":1}', ['a' => 1]];
        yield 'message without a JSON form' => ['type.googleapis.com/shop.Order', "\x08\x01", [
            '@type' => 'type.googleapis.com/shop.Order',
            'value' => 'CAE=',
        ]];
        yield 'message whose bytes are valid JSON' => ['type.googleapis.com/shop.Order', "\x0A\x0A1234567890", [
            '@type' => 'type.googleapis.com/shop.Order',
            'value' => 'CgoxMjM0NTY3ODkw',
        ]];
        yield 'untyped JSON' => ['', '{"a":1}', ['a' => 1]];
        yield 'untyped bytes' => ['', "\xFF\x00", "\xFF\x00"];
    }

    public function testJobsAreDeletedByPrefixButNeverAllAtOnce(): void
    {
        $this->sidecar->respondToRpc('dapr.proto.runtime.v1.Dapr/DeleteJobsByPrefix', []);
        $this->client->jobs->deleteByPrefix('report-');
        self::assertSame(['name_prefix' => 'report-'], $this->sidecar->rpcs[0]['request']);

        $this->expectException(InvalidArgumentException::class);
        $this->client->jobs->deleteByPrefix('');
    }

    public function testRemindersAreDeletedForATypeOrOneActor(): void
    {
        $method = 'dapr.proto.runtime.v1.Dapr/UnregisterActorRemindersByType';
        $this->sidecar->respondToRpc($method, []);
        $this->client->actor->deleteReminders('Counter');
        self::assertSame([['actor_type' => 'Counter']], array_column($this->sidecar->rpcs, 'request'));

        // Dapr finds the reminders by the prefix of the actor, and so returns those of `c1||b` as well.
        $this->sidecar->respond('GET', '/v1.0/actors/Counter/c1/reminders', ['reminders' => [
            ['name' => 'own', 'actorID' => 'c1'],
            ['name' => 'other', 'actorID' => 'c1||b'],
        ]]);
        $this->sidecar->respond('DELETE', '/v1.0/actors/Counter/c1/reminders/own', null);
        $this->client->actor->deleteReminders('Counter', 'c1');
        self::assertSame(['GET', 'DELETE'], array_column($this->sidecar->requests, 'method'));
        self::assertCount(1, $this->sidecar->rpcs);

        $this->expectException(InvalidArgumentException::class);
        $this->client->actor->deleteReminders('Counter', '');
    }

    public function testTheFakeThrowsConfiguredFailuresAndNamesMissingResponses(): void
    {
        $method = 'TaskHubSidecarService/GetInstanceHistory';
        $this->sidecar->respondToRpc($method, new GrpcException(GrpcStatus::NOT_FOUND, 'no such instance'));
        try {
            $this->client->workflow->getHistory('nope');
            self::fail('Expected the configured failure');
        } catch (GrpcException $failure) {
            self::assertSame(GrpcStatus::NOT_FOUND, $failure->status);
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ListJobs');
        $this->client->jobs->list();
    }

    #[TestWith(['No/Such', []])]
    #[TestWith(['TaskHubSidecarService/ListInstanceIDs', ['ids' => []]])]
    public function testTheFakeRejectsResponsesNoSidecarCanGive(string $method, array $answer): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->sidecar->respondToRpc($method, $answer);
    }

    public function testAnUnknownMethodIsRejectedBeforeConnecting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GrpcTransport(new SidecarConfig(grpcEndpoint: '127.0.0.1:1'))->call('No/Such', []);
    }

    /**
     * A server that accepts the connection and then stays silent, as a stalled TLS handshake or an overloaded sidecar.
     */
    #[TestWith(['127.0.0.1', 0.4, 5.0])]
    #[TestWith(['https://127.0.0.1', 5.0, 0.4])]
    public function testASilentServerDelaysNeitherTheDeadlineNorSiblings(string $host, float $timeout, float $connect): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $port = substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "{$host}:{$port}"), $timeout, $connect);
        $began = hrtime(true);
        $elapsed = static fn(): float => (hrtime(true) - $began) / 1e9;

        $failure = null;
        $siblingAt = null;
        \Dapr\Concurrency\Concurrent::all(
            static function () use ($rpc, &$failure): void {
                try {
                    $rpc->call('TaskHubSidecarService/Hello', []);
                } catch (\Dapr\Exceptions\DaprException $caught) {
                    $failure = $caught;
                }
            },
            static function () use (&$siblingAt, $elapsed): void {
                $siblingAt = $elapsed();
            },
        );
        self::assertInstanceOf(\Dapr\Exceptions\SidecarUnavailable::class, $failure);
        self::assertLessThan(0.3, $siblingAt);
        self::assertLessThan(1.5, $elapsed());

        // Outside a group the deadline holds as well
        $began = hrtime(true);
        try {
            $rpc->call('TaskHubSidecarService/Hello', []);
            self::fail('Expected the call to time out');
        } catch (\Dapr\Exceptions\DaprException) {
            self::assertLessThan(1.5, $elapsed());
        }
    }

    #[TestWith([5.0, 5.0])]
    #[TestWith([0.0, 0.0])]
    public function testACallOpensAConnectionAndClosesIt(float $timeout, float $connect): void
    {
        $listener = new \Dapr\Tests\Mocks\GrpcListener();
        $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "localhost:{$listener->port}"), $timeout, $connect);

        self::assertSame([[]], \Dapr\Concurrency\Concurrent::all(static fn(): array => $rpc->call('TaskHubSidecarService/Hello', [])));
        self::assertSame(['/TaskHubSidecarService/Hello'], array_column($listener->connections[0]->headers, ':path'));
    }

    #[TestWith(['h2', null])]
    #[TestWith(['http/1.1', 'did not negotiate HTTP/2'])]
    public function testACallUsesTlsForAnHttpsEndpoint(string $protocol, ?string $failure): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
        openssl_pkey_export($key, $privateKey);
        $file = (string) tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($file, $certificate . $privateKey);
        $before = getenv('SSL_CERT_FILE');
        putenv("SSL_CERT_FILE={$file}");
        try {
            $listener = new \Dapr\Tests\Mocks\GrpcListener($file, $protocol);
            $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "https://localhost:{$listener->port}"), 5.0);
            if ($failure !== null) {
                $this->expectException(ConnectionFailed::class);
                $this->expectExceptionMessage($failure);
            }
            self::assertSame([[]], \Dapr\Concurrency\Concurrent::all(static fn(): array => $rpc->call('TaskHubSidecarService/Hello', [])));
        } finally {
            putenv($before === false ? 'SSL_CERT_FILE' : "SSL_CERT_FILE={$before}");
            unlink($file);
        }
    }

    #[TestWith(['127.0.0.1'])]
    #[TestWith(['https://127.0.0.1'])]
    public function testACallCanBeCancelledWhileItConnects(string $host): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $port = substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "{$host}:{$port}"));
        $began = hrtime(true);

        self::assertSame('first', \Dapr\Concurrency\Concurrent::race(
            static fn(): array => $rpc->call('TaskHubSidecarService/Hello', []),
            static function (): string {
                \Dapr\Concurrency\Concurrent::delay(0.02);

                return 'first';
            },
        ));
        self::assertLessThan(1.0, (hrtime(true) - $began) / 1e9);
    }

    public function testCallsReachTheConfiguredGrpcPort(): void
    {
        $this->expectException(ConnectionFailed::class);
        $this->expectExceptionMessageMatches('/gRPC port .*refused/');
        new GrpcTransport(new SidecarConfig(grpcEndpoint: '127.0.0.1:1'))->call('TaskHubSidecarService/Hello', []);
    }
}
