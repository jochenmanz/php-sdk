<?php

declare(strict_types=1);

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\ConfigurationItem;
use Dapr\Configuration\ConfigurationWorker;
use Dapr\Configuration\Internal\ConfigurationStream;
use Dapr\Exceptions\GrpcException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Mocks\GrpcServer;
use Dapr\Testing\FakeSidecar;
use Dapr\Worker\Internal\StreamWorker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Configuration changes that arrive over a gRPC stream.
 */
class ConfigurationWorkerTest extends TestCase
{
    use \Dapr\Mocks\CleanDaprEnvironment;

    /** @var list<ConfigurationUpdate> */
    private array $updates = [];

    /** @var list<array<string, mixed>> */
    private array $requests = [];

    private ?StreamWorker $worker = null;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    public function testTheCurrentValuesComeFirstAndThenEveryChange(): void
    {
        $this->receive([[
            ['beta' => ['value' => 'off', 'version' => '2', 'metadata' => ['by' => 'ada']]],
            ['gone' => [], 'empty' => ['value' => '', 'version' => '3']],
        ]], [['beta' => ['value' => 'on', 'version' => '1']]], stopAfter: 3);

        self::assertEquals([
            new ConfigurationUpdate('flags', 'sub-1', ['beta' => new ConfigurationItem('on', '1')], []),
            new ConfigurationUpdate('flags', 'sub-1', ['beta' => new ConfigurationItem('off', '2', ['by' => 'ada'])], []),
            new ConfigurationUpdate('flags', 'sub-1', ['empty' => new ConfigurationItem('', '3')], ['gone']),
        ], $this->updates);
        self::assertSame([['store_name' => 'flags', 'keys' => ['beta'], 'metadata' => ['x' => 'y']]], $this->requests);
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

    public function testAFailingCallbackDoesNotEndTheWorker(): void
    {
        $this->receive(
            [[['beta' => ['value' => 'off', 'version' => '2']]]],
            [[]],
            stopAfter: 2,
            onUpdate: static fn(): never => throw new RuntimeException('cannot apply'),
        );

        self::assertCount(2, $this->updates);
    }

    public function testARejectedSubscriptionEndsTheWorkerAfterSeveralAttempts(): void
    {
        $this->sidecars = array_map(static fn(): GrpcServer => new GrpcServer(
            static fn(GrpcServer $server, int $stream) => $server->end($stream, 3, 'no such store'),
        ), range(1, 5));

        $this->expectException(GrpcException::class);
        $this->expectExceptionMessage('no such store');
        $this->serve(new FakeSidecar(), null, static function (): void {});
    }

    public function testTheStoreNeedsAName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ConfigurationWorker('', static fn(): null => null);
    }

    /**
     * @param list<list<array<string, array<string, mixed>>|null>> $changes by connection; null breaks the first one
     * @param list<array<string, array<string, string>>> $current values in the store at each connection
     */
    private function receive(array $changes, array $current, int $stopAfter, ?Closure $onUpdate = null): void
    {
        $http = new FakeSidecar();
        foreach ($current as $values) {
            $http->respondOnce('GET', '/v1.0/configuration/flags', $values);
        }
        $this->sidecars = array_map($this->sidecar(...), $changes);
        $this->serve($http, $stopAfter, $onUpdate ?? static fn(): null => null, [
            in_array(null, $changes[0], true),
        ]);
    }

    private function serve(FakeSidecar $http, ?int $stopAfter, Closure $onUpdate, array $closing = []): void
    {
        $next = 0;
        $stream = new ConfigurationStream(
            ['store_name' => 'flags', 'keys' => ['beta'], 'metadata' => ['x' => 'y']],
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
            $http->client()->configuration,
            new NullLogger(),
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
