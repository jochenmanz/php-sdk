<?php

declare(strict_types=1);

namespace Dapr\Tests\Configuration;

use Closure;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\ConfigurationItem;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Concurrent;
use Dapr\Configuration\ConfigurationWorker;
use Dapr\Configuration\Internal\ConfigurationStream;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Testing\FakeSidecar;
use Dapr\Worker\Internal\StreamWorker;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Configuration changes that arrive over a gRPC stream.
 */
class ConfigurationWorkerTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    /** @var list<ConfigurationUpdate> */
    private array $updates = [];

    /** @var list<array<string, mixed>> */
    private array $requests = [];

    private ?StreamWorker $worker = null;

    private FakeSidecar $store;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    public function testTheCurrentValuesComeFirstAndThenEveryChange(): void
    {
        $this->receive([[
            ['beta' => ['value' => 'off', 'version' => '2']],
            ['gone' => [], 'empty' => ['value' => '', 'version' => '3']],
        ]], [
            ['beta' => ['value' => 'on', 'version' => '1'], 'gone' => ['value' => 'x', 'version' => '1']],
            ['beta' => ['value' => 'off', 'version' => '2', 'metadata' => ['by' => 'ada']]],
            ['empty' => ['value' => '', 'version' => '3']],
        ], stopAfter: 3);

        self::assertEquals([
            new ConfigurationUpdate('flags', 'sub-1', [
                'beta' => new ConfigurationItem('on', '1'),
                'gone' => new ConfigurationItem('x', '1'),
            ], []),
            new ConfigurationUpdate('flags', 'sub-1', ['beta' => new ConfigurationItem('off', '2', ['by' => 'ada'])], []),
            new ConfigurationUpdate('flags', 'sub-1', ['empty' => new ConfigurationItem('', '3')], ['gone']),
        ], $this->updates);
        self::assertSame([['store_name' => 'flags', 'keys' => ['beta'], 'metadata' => ['x' => 'y', 'pgNotifyChannel' => 'changes']]], $this->requests);
        self::assertSame(
            [['beta'], ['beta'], ['gone', 'empty']],
            array_map(static fn(array $query): array => (array) $query['key'], array_column($this->store->requests, 'query')),
        );
        // Postgres would find nothing if it were asked for the channel
        self::assertStringNotContainsString('pgNotifyChannel', (string) json_encode($this->store->requests));
    }

    public function testAChangeThatWasOvertakenIsNotApplied(): void
    {
        $newest = ['beta' => ['value' => '3', 'version' => '3']];
        $this->receive([[
            ['beta' => ['value' => '2', 'version' => '2']], // waited while the values were read
            ['other' => ['value' => 'x', 'version' => '1']],
        ]], [$newest, $newest, ['other' => ['value' => 'x', 'version' => '1']]], stopAfter: 2);

        self::assertSame(
            [['beta' => '3'], ['other' => 'x']],
            array_map(static fn(ConfigurationUpdate $update): array => array_map(
                static fn(ConfigurationItem $item): string => $item->value,
                $update->items,
            ), $this->updates),
        );
    }

    public function testEachChangeIsReportedOnce(): void
    {
        $item = static fn(string $value): array => ['a' => ['value' => $value, 'version' => 'always the same']];
        $changed = ['a' => ['value' => 'the store tells it']];
        $this->receive(
            [[$changed, ['never there' => []], ['a' => []], $changed]],
            [$item('1'), $item('2'), [], [], $item('2')],
            stopAfter: 4,
        );

        self::assertSame([[['a' => '1'], []], [['a' => '2'], []], [[], ['a']], [['a' => '2'], []]], array_map(
            static fn(ConfigurationUpdate $update): array => [
                array_map(static fn(ConfigurationItem $item): string => $item->value, $update->items),
                $update->deletedKeys,
            ],
            $this->updates,
        ));
    }

    public function testAWorkerSubscribesToTheKeysOfItsStoreUntilItIsStopped(): void
    {
        $worker = null;
        $request = null;
        $sidecar = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path, string $bytes) use (&$worker, &$request): void {
            if (str_ends_with($path, '/SubscribeConfiguration')) {
                $request = new Codec()->decode('SubscribeConfigurationRequest', $bytes);
                $worker?->stop();

                return;
            }
            $server->respond($stream, '');
            $server->end($stream);
        });
        $worker = new ConfigurationWorker('flags', static fn(): null => null, ['beta'], ['x' => 'y'], new SidecarConfig(grpcEndpoint: "127.0.0.1:{$sidecar->port}"));

        $worker->run();

        self::assertSame(['store_name' => 'flags', 'keys' => ['beta'], 'metadata' => ['x' => 'y']], $request);
    }

    #[TestWith(['', 60.0])]
    #[TestWith(['flags', 0.0])]
    public function testAWorkerNeedsAStoreAndTimeBetweenComparisons(string $store, float $compareEvery): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigurationWorker($store, static fn(): null => null, compareEvery: $compareEvery);
    }

    public function testASidecarThatDrainsWithoutAnAnswerEndsTheWorker(): void
    {
        $this->sidecars = array_map(static fn(): GrpcServer => GrpcServer::drainingSilently(), range(1, 5));

        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('before it had served anything');
        $this->serve(new FakeSidecar()->client()->configuration, null, static fn(): null => null, compareEvery: 0.01);
    }

    public function testAReconnectReportsWhatWasMissed(): void
    {
        $this->receive(
            [[null], []],
            [
                ['a' => ['value' => '1', 'version' => '1'], '7' => ['value' => '1', 'version' => '1']],
                ['a' => ['value' => '2', 'version' => '2']],
            ],
            stopAfter: 2,
        );

        self::assertSame([[['a', 7], []], [['a'], ['7']]], array_map(
            static fn(ConfigurationUpdate $update): array => [array_keys($update->items), $update->deletedKeys],
            $this->updates,
        ));
        self::assertSame('2', $this->updates[1]->items['a']->value);
    }

    public function testAComparisonFindsChangesThatDaprDidNotReport(): void
    {
        $item = static fn(string $value): array => ['value' => $value, 'version' => $value];
        $this->receive(
            [[]],
            [['a' => $item('1'), 'b' => $item('1')], ['a' => $item('1'), 'b' => $item('1')], ['a' => $item('2')]],
            stopAfter: 2,
            compareEvery: 0.05,
        );

        self::assertEquals(
            new ConfigurationUpdate('flags', 'sub-1', ['a' => new ConfigurationItem('2', '2')], ['b']),
            $this->updates[1],
        );
    }

    public function testTheStoreIsComparedSoonAfterALateConfirmation(): void
    {
        $item = static fn(string $value): array => ['a' => ['value' => $value, 'version' => $value]];
        $http = $this->store = new FakeSidecar();
        $http->respondOnce('GET', '/v1.0/configuration/flags', $item('1'));
        $http->respondOnce('GET', '/v1.0/configuration/flags', $item('2'));
        $this->sidecars = [new GrpcServer()];

        Concurrent::race(
            fn() => $this->serve($http->client()->configuration, 2, static fn(): null => null, settling: 0.05),
            function (): void {
                Concurrent::delay(0.06); // longer than the pause that belongs to the confirmation
                $this->sidecars[0]->respond(1, new Codec()->encode('SubscribeConfigurationResponse', ['id' => 'sub-1']));
                Concurrent::delay(2);
            },
        );

        // Components may subscribe after they have confirmed it, so a change of that moment comes without a message
        self::assertCount(2, $this->updates);
        self::assertSame('2', $this->updates[1]->items['a']->value);
    }

    public function testAnUpdateThatFailedIsRepeatedEvenIfTheStoreIsEmpty(): void
    {
        $this->receive([[]], [[], []], stopAfter: 2, onUpdate: function (): void {
            count($this->updates) === 1 && throw new RuntimeException('cannot apply');
        }, compareEvery: 0.05);

        self::assertEquals($this->updates[0], $this->updates[1]);
    }

    public function testACallbackFinishesAlthoughTheConnectionIsLost(): void
    {
        $finished = [];
        $this->receive(
            [[['beta' => []]], []],
            [['beta' => ['value' => 'on', 'version' => '1']], [], []],
            stopAfter: null,
            onUpdate: function (ConfigurationUpdate $update) use (&$finished): void {
                if ($update->deletedKeys !== []) {
                    $this->sidecars[0]->end(1, 14, 'going away');
                    Concurrent::delay(0.02);
                    $this->worker?->stop();
                }
                $finished[] = $update->deletedKeys;
            },
        );

        self::assertSame([[], ['beta']], $finished);
    }

    public function testAStopDoesNotWaitForTheValues(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $silent = 'http://' . stream_socket_get_name($socket, false);
        $configuration = new ConfigurationHandler(new CurlTransport(new SidecarConfig($silent), timeout: 5.0));
        $this->sidecars = [$this->sidecar([])];
        $began = hrtime(true);
        Concurrent::all(
            fn() => $this->serve($configuration, null, static fn(): null => null),
            function (): void {
                Concurrent::delay(0.1);
                $this->worker?->stop();
            },
        );

        self::assertSame([], $this->updates);
        self::assertLessThan(1.5, (hrtime(true) - $began) / 1e9);
    }

    public function testARejectedSubscriptionEndsTheWorker(): void
    {
        $this->sidecars = array_map(static fn(): GrpcServer => new GrpcServer(
            static fn(GrpcServer $server, int $stream) => $server->end($stream, 3, 'no such store'),
        ), range(1, 5));

        $this->expectException(GrpcException::class);
        $this->expectExceptionMessage('no such store');
        $this->serve(new FakeSidecar()->client()->configuration, null, static function (): void {});
    }

    /**
     * @param list<list<array<string, array<string, mixed>>|null>> $changes by connection; null breaks the first one
     * @param list<array<string, array<string, mixed>>> $current what the store answers to one read after the other
     */
    private function receive(array $changes, array $current, ?int $stopAfter, ?Closure $onUpdate = null, float $compareEvery = 60.0): void
    {
        $http = $this->store = new FakeSidecar();
        foreach ($current as $values) {
            $http->respondOnce('GET', '/v1.0/configuration/flags', $values);
        }
        $this->sidecars = array_map($this->sidecar(...), $changes);
        $this->serve($http->client()->configuration, $stopAfter, $onUpdate ?? static fn(): null => null, [
            in_array(null, $changes[0], true),
        ], $compareEvery);
    }

    private function serve(ConfigurationHandler $http, ?int $stopAfter, Closure $onUpdate, array $closing = [], float $compareEvery = 60.0, float $settling = 2.0): void
    {
        $next = 0;
        $stream = new ConfigurationStream(
            ['store_name' => 'flags', 'keys' => ['beta'], 'metadata' => ['x' => 'y', 'pgNotifyChannel' => 'changes']],
            function (ConfigurationUpdate $update) use ($stopAfter, $onUpdate, $closing): void {
                $this->updates[] = $update;
                if (count($this->updates) === $stopAfter) {
                    $this->worker?->stop();
                }
                $onUpdate($update);
                if ($closing[count($this->updates) - 1] ?? false) {
                    $this->sidecars[0]->end(1, 14, 'going away');
                }
            },
            $http,
            new NullLogger(),
            compareEvery: $compareEvery,
            settling: $settling,
        );
        $this->worker = new StreamWorker('configuration', function () use (&$next): Channel {
            return new Channel($this->sidecars[$next++]->client);
        }, $stream, new NullLogger(), firstDelayMs: 2);
        $this->worker->run();
    }

    /**
     * @param list<array<string, array<string, mixed>>|null> $changes
     */
    private function sidecar(array $changes): GrpcServer
    {
        return new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $bytes) use ($changes): void {
            self::assertSame('/dapr.proto.runtime.v1.Dapr/SubscribeConfiguration', $path);
            $codec = new Codec();
            $this->requests[] = $codec->decode('SubscribeConfigurationRequest', $bytes);
            $send = static fn(array $items): string => $codec->encode(
                'SubscribeConfigurationResponse',
                ['id' => 'sub-1', 'items' => $items],
            );
            $server->respond($stream, $send([]), ...array_map($send, array_filter($changes, is_array(...))));
        });
    }
}
