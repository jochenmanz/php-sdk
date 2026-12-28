<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Psr\Log\LoggerInterface;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Actors\ActorConfig;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Tests\Fixtures\Laravel\Application;
use Dapr\Tests\Fixtures\Laravel\Cart;
use Dapr\Tests\Fixtures\Laravel\Counter;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

interface LaravelCounterClient
{
    public function get(): int;
}

class LaravelProviderTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    public function testActorProxiesAreWrittenToTheConfiguredCacheDirectory(): void
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        $dir = $temporary . '/dapr-laravel-proxies-' . bin2hex(random_bytes(4));
        try {
            $app = $this->app(['actor_proxy_cache_dir' => $dir]);

            $proxy = $app->make(\Dapr\Actors\ActorProxy::class)->get(LaravelCounterClient::class, '1', 'Counter');

            self::assertInstanceOf(LaravelCounterClient::class, $proxy);
            self::assertCount(1, glob($dir . '/*.php') ?: []);
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testClientSettingsReachTheTransport(): void
    {
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com');
        $settings = static fn(SidecarTransport $http): array => array_diff_key($http->__debugInfo(), ['apiToken' => true]);

        self::assertSame(
            ['endpoint' => 'https://dapr.example.com', 'timeout' => 7000, 'connectTimeout' => 1500, 'retries' => 2],
            $settings($this->app(['client' => ['timeout' => 7, 'connect_timeout' => 1.5, 'retries' => 2]])->make(SidecarTransport::class)),
        );
        // No limit; and what comes from the environment is text
        self::assertSame(
            ['endpoint' => 'https://dapr.example.com', 'timeout' => 0, 'connectTimeout' => 5000, 'retries' => 2],
            $settings($this->app(['client' => ['timeout' => null, 'retries' => '2']])->make(SidecarTransport::class)),
        );
    }

    public function testCallsAreLoggedOnlyIfConfigured(): void
    {
        putenv('DAPR_HTTP_ENDPOINT=http://127.0.0.1:1');
        $lines = [];
        foreach ([[], ['client' => ['log_calls' => true]]] as $dapr) {
            $app = $this->app($dapr);
            $logger = new TopicLogger();
            $app->instance(LoggerInterface::class, $logger);
            try {
                $app->make(DaprClient::class)->metadata->get();
            } catch (SidecarUnavailable) {
            }
            $lines[] = count($logger->records);
        }

        self::assertSame([0, 1], $lines);
    }

    public function testOperationsOverGrpcUseTheBoundTransportAndTheClientSettings(): void
    {
        $app = $this->app(['client' => ['timeout' => 7, 'connect_timeout' => 1.5]]);
        self::assertEquals(
            new \Dapr\Client\Internal\Transport\GrpcTransport(\Dapr\Client\SidecarConfig::fromEnvironment(), 7.0, 1.5),
            $app->make(\Dapr\Client\Internal\Transport\RpcTransport::class),
        );

        $app = $this->app([]);
        $fake = new \Dapr\Testing\FakeSidecar();
        $fake->respondToRpc('dapr.proto.runtime.v1.Dapr/UnregisterActorRemindersByType', []);
        $fake->respondToRpc('dapr.proto.runtime.v1.Dapr/ListJobs', []);
        $fake->respondToRpc('TaskHubSidecarService/GetInstanceHistory', []);
        $app->instance(\Dapr\Client\Internal\Transport\RpcTransport::class, $fake);
        $client = $app->make(\Dapr\Client\DaprClient::class);
        $client->actor->deleteReminders('Demo');
        $client->jobs->list();
        $client->workflow->getHistory('a');

        self::assertCount(3, $fake->rpcs, 'Every handler must use the transport of the container');
    }

    public function testDaprIsToldTheConfiguredActorsAndTheirSettings(): void
    {
        self::assertEquals([
            'entities' => ['Foo', 'Cart'],
            'actorIdleTimeout' => '1h0m0s0us',
            'actorScanInterval' => '0h0m30s0us',
            'drainOngoingCallTimeout' => '0h1m30s0us',
            'drainRebalancedActors' => true,
            'remindersStoragePartitions' => 3,
            'reentrancy' => ['enabled' => true, 'maxStackDepth' => 8],
        ], $this->answer('/dapr/config', [
            'actors' => [['class' => Counter::class, 'type' => 'Foo'], ['class' => Cart::class]],
            'actors_config' => [
                'idle_timeout' => 3600,
                'scan_interval' => 'PT30S',
                'drain_timeout' => '90',
                'drain_enabled' => true,
                'reminders_storage_partitions' => 3,
                'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
            ],
        ]));
    }

    /** With several processes, an actor that stays in memory may work with an old state. */
    public function testActorsStayInMemoryOnlyIfConfigured(): void
    {
        self::assertFalse($this->app(['actors_config' => ['idle_timeout' => 60]])->make(ActorConfig::class)->keepsActive());
        self::assertTrue($this->app(['actors_config' => ['keep_active' => true]])->make(ActorConfig::class)->keepsActive());
    }

    public function testThePublishedConfigurationLeavesTheSettingsToDapr(): void
    {
        $published = require __DIR__ . '/../../../src/Bridge/Laravel/Resources/config/dapr.php';

        self::assertSame(['entities' => []], $this->answer('/dapr/config', $published));
        self::assertSame([], $this->answer('/dapr/subscribe', $published));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfigurations(): iterable
    {
        $reentrancy = static fn(mixed $value): array => ['actors_config' => ['reentrancy' => $value]];
        yield 'timeout' => [['client' => ['timeout' => 'typo']], 'timeout'];
        yield 'retries' => [['client' => ['retries' => 'two']], 'retries'];
        yield 'negative timeout' => [['client' => ['timeout' => -1]], 'dapr.client.timeout'];
        yield 'negative retries' => [['client' => ['retries' => -1]], 'dapr.client.retries'];
        yield 'actors as text' => [['actors' => Counter::class], 'dapr.actors must be a list'];
        yield 'actor as text' => [['actors' => [Counter::class]], 'dapr.actors: entry "0"'];
        yield 'actor settings as text' => [['actors_config' => 'x'], 'dapr.actors_config must be an array'];
        yield 'partitions as text' => [['actors_config' => ['reminders_storage_partitions' => 'many']], 'reminders_storage_partitions'];
        yield 'subscriptions as text' => [['subscriptions' => 'orders'], 'dapr.subscriptions must be a list'];
        yield 'subscription as a number' => [['subscriptions' => [7]], 'dapr.subscriptions must be a list'];
        yield 'topic as a list' => [['subscriptions' => [['pubsub_name' => 'bus', 'topic' => ['a']]]], 'dapr.subscriptions[0].topic must be a string'];
        $subscription = static fn(array $more): array => ['subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'a', ...$more]]];
        yield 'metadata as text' => [$subscription(['metadata' => 'x']), 'dapr.subscriptions[0].metadata must be an array'];
        yield 'metadata with a list' => [$subscription(['metadata' => ['x' => [1]]]), 'dapr.subscriptions[0].metadata.x'];
        yield 'bulk as text' => [$subscription(['bulk' => 'yes']), 'dapr.subscriptions[0].bulk must be'];
        yield 'bulk count as text' => [$subscription(['bulk' => ['max_messages_count' => 'ten']]), 'dapr.subscriptions[0].bulk.max_messages_count must be an integer'];
        yield 'bindings as a map' => [['bindings' => ['cron' => []]], 'dapr.bindings must be a list'];
        yield 'binding as text' => [['bindings' => ['cron']], 'dapr.bindings must be a list'];
        yield 'invocation with an empty HTTP method' => [
            ['invocations' => [['method' => 'x', 'handler' => 'x', 'http_methods' => ['']]]],
            'dapr.invocations[0].http_methods',
        ];
        yield 'two classes for one actor type' => [
            ['actors' => [['class' => Counter::class, 'type' => 'Foo'], ['class' => Cart::class, 'type' => 'Foo']]],
            'dapr.actors: type "Foo"',
        ];
        yield 'actors as a map' => [['actors' => ['Foo' => Counter::class]], 'dapr.actors: entry "Foo"'];
        yield 'actor without a class' => [['actors' => [['type' => 'Foo']]], 'dapr.actors[0].class'];
        yield 'unknown actor class' => [['actors' => [['class' => 'No\Such\Actor']]], 'No\Such\Actor'];
        yield 'no duration' => [['actors_config' => ['scan_interval' => 'soon']], 'dapr.actors_config.scan_interval'];
        yield 'duration of zero' => [['actors_config' => ['scan_interval' => 0]], 'dapr.actors_config.scan_interval'];
        yield 'months have no fixed length' => [['actors_config' => ['scan_interval' => 'P1M']], 'dapr.actors_config.scan_interval'];
        yield 'text as a switch' => [['actors_config' => ['drain_enabled' => 'yes']], 'dapr.actors_config.drain_enabled'];
        yield 'no stack depth' => [$reentrancy(['enabled' => true, 'max_stack_depth' => 0]), 'max_stack_depth'];
        yield 'reentrancy as a switch' => [$reentrancy(true), 'dapr.actors_config.reentrancy'];
        yield 'subscription without a topic' => [['subscriptions' => [['pubsub_name' => 'bus']]], 'dapr.subscriptions[0].topic'];
        yield 'binding without a handler' => [['bindings' => [['name' => 'cron']]], 'dapr.bindings[0].handler'];
        yield 'job without a name' => [['jobs' => [['handler' => 'x']]], 'dapr.jobs[0].name'];
        yield 'invocation without a method' => [['invocations' => [['handler' => 'x']]], 'dapr.invocations[0].method'];
        yield 'invocation without a handler' => [['invocations' => [['method' => 'x']]], 'dapr.invocations[0].handler'];
        yield 'invocation without HTTP methods' => [
            ['invocations' => [['method' => 'x', 'handler' => 'x', 'http_methods' => []]]],
            'dapr.invocations[0].http_methods',
        ];
    }

    /** @param array<string, mixed> $dapr */
    #[DataProvider('invalidConfigurations')]
    public function testAnInvalidConfigurationIsRefusedAndNamesItsKey(array $dapr, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->app($dapr)->make(DaprAppHandler::class);
    }

    public function testDaprIsToldTheConfiguredSubscriptionsWithEveryOption(): void
    {
        $subscriptions = $this->answer('/dapr/subscribe', [
            'subscriptions' => [
                [
                    'pubsub_name' => 'orders-bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'handler' => \Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler::class,
                    'metadata' => ['rawPayload' => true, 'disabled' => false, 'ttl' => 30, 'label' => 'orders'],
                    'dead_letter_topic' => 'orders-dead',
                    'bulk' => ['enabled' => true, 'max_messages_count' => 10, 'max_await_duration_ms' => 500],
                ],
                ['pubsub_name' => 'orders-bus', 'topic' => 'returns'],
                ['pubsub_name' => 'orders-bus', 'topic' => 'audit', 'bulk' => ['enabled' => false]],
                ['pubsub_name' => 'orders-bus', 'topic' => 'many', 'bulk' => ['max_messages_count' => 5]],
                ['pubsub_name' => 'orders-bus', 'topic' => 'more', 'bulk' => true],
            ],
        ]);

        self::assertSame(
            [
                [
                    'pubsubname' => 'orders-bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'metadata' => ['rawPayload' => 'true', 'disabled' => 'false', 'ttl' => '30', 'label' => 'orders'],
                    'deadLetterTopic' => 'orders-dead',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 10, 'maxAwaitDurationMs' => 500],
                ],
                ['pubsubname' => 'orders-bus', 'topic' => 'returns', 'route' => '/dapr/pubsub/orders-bus/returns'],
                ['pubsubname' => 'orders-bus', 'topic' => 'audit', 'route' => '/dapr/pubsub/orders-bus/audit'],
                [
                    'pubsubname' => 'orders-bus',
                    'topic' => 'many',
                    'route' => '/dapr/pubsub/orders-bus/many',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 5],
                ],
                ['pubsubname' => 'orders-bus', 'topic' => 'more', 'route' => '/dapr/pubsub/orders-bus/more', 'bulkSubscribe' => ['enabled' => true]],
            ],
            $subscriptions,
        );
    }

    /**
     * What Dapr reads from the app at its start.
     *
     * @param array<string, mixed> $dapr
     *
     * @return array<array-key, mixed>
     */
    private function answer(string $path, array $dapr): array
    {
        $response = $this->app($dapr)->make(DaprAppHandler::class)->handle(new ServerRequest('GET', $path));

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $dapr
     */
    private function app(array $dapr): Application
    {
        $app = new Application(['dapr' => $dapr]);
        new DaprServiceProvider($app)->register();

        return $app;
    }
}
