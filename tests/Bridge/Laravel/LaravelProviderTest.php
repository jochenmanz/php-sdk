<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Actors\ActorConfig;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use DateInterval;
use Dapr\Tests\Fixtures\Laravel\Application;
use Dapr\Tests\Fixtures\Laravel\Cart;
use Dapr\Tests\Fixtures\Laravel\Counter;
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

    public function testDefaultMiddlewareHonorsContainerBindings(): void
    {
        $app = $this->app([]);
        $tokenAuth = new \Dapr\Middleware\Defaults\TokenAuth();
        $app->instance(\Dapr\Middleware\Defaults\TokenAuth::class, $tokenAuth);

        $middleware = $app->make(\Dapr\Middleware\HttpMiddlewareConfiguration::class);

        self::assertSame($tokenAuth, $middleware->requestMiddleware[1]);
    }

    public function testActorProxiesAreWrittenToTheConfiguredCacheDirectory(): void
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        $dir = $temporary . '/dapr-laravel-proxies-' . bin2hex(random_bytes(4));
        try {
            $app = $this->app(['actor_proxy_cache_dir' => $dir]);
            $app->instance(\Psr\Log\LoggerInterface::class, new \Psr\Log\NullLogger());

            $proxy = $app->make(\Dapr\Actors\ActorProxy::class)->get(LaravelCounterClient::class, '1', 'Counter');

            self::assertInstanceOf(LaravelCounterClient::class, $proxy);
            self::assertCount(1, glob($dir . '/*.php') ?: []);
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testClientSettingsReachTheHttpClient(): void
    {
        $http = $this->app(['client' => [
            'timeout' => 7,
            'connect_timeout' => 1.5,
            'retries' => 2,
        ]])->make(\Dapr\Bridge\Laravel\DaprServiceProvider::HTTP_CLIENT);

        self::assertSame(7.0, $http->getConfig('timeout'));
        self::assertSame(1.5, $http->getConfig('connect_timeout'));
        self::assertInstanceOf(\GuzzleHttp\HandlerStack::class, $http->getConfig('handler'));
    }

    public function testOperationsOverGrpcUseTheBoundTransportAndTheClientSettings(): void
    {
        $app = $this->app(['client' => ['timeout' => 7, 'connect_timeout' => 1.5]]);
        self::assertEquals(
            new \Dapr\Client\Transport\GrpcTransport(\Dapr\Client\SidecarConfig::fromEnvironment(), 7.0, 1.5),
            $app->make(\Dapr\Client\Transport\RpcTransport::class),
        );

        $app = $this->app([]);
        $fake = new \Dapr\Testing\FakeSidecar();
        $fake->respondToRpc('dapr.proto.runtime.v1.Dapr/UnregisterActorRemindersByType', []);
        $fake->respondToRpc('dapr.proto.runtime.v1.Dapr/ListJobs', []);
        $fake->respondToRpc('TaskHubSidecarService/GetInstanceHistory', []);
        $app->instance(\Dapr\Client\Transport\RpcTransport::class, $fake);
        $client = $app->make(\Dapr\Client\DaprClient::class);
        $client->actor->deleteReminders('Demo');
        $client->jobs->list();
        $client->workflow->getHistory('a');

        self::assertCount(3, $fake->rpcs, 'Every handler must use the transport of the container');
    }

    public function testTheSidecarClientCarryingTheApiTokenIsNotTheAppsGuzzleClient(): void
    {
        $app = $this->app([]);

        self::assertFalse($app->bound(\GuzzleHttp\Client::class));
        self::assertFalse($app->bound(\GuzzleHttp\ClientInterface::class));
        self::assertInstanceOf(\GuzzleHttp\Client::class, $app->make(DaprServiceProvider::HTTP_CLIENT));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidClientSettings(): iterable
    {
        yield 'non-numeric timeout' => [['timeout' => 'typo']];
        yield 'negative connect timeout' => [['connect_timeout' => -1]];
        yield 'non-integer retries' => [['retries' => 'two']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidClientSettings')]
    public function testAnInvalidClientSettingIsRefusedInsteadOfDropped(array $client): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->app(['client' => $client])->make(DaprServiceProvider::HTTP_CLIENT);
    }

    public function testANullTimeoutMeansNoLimitAndRetriesMayComeFromTheEnvironmentAsText(): void
    {
        $http = $this->app(['client' => ['timeout' => null, 'retries' => '2']])->make(DaprServiceProvider::HTTP_CLIENT);

        self::assertEmpty($http->getConfig('timeout'), 'null timeout means no limit');
    }

    public function testTheSidecarIsFoundByEndpointUnlessAPortIsConfigured(): void
    {
        $previous = getenv('DAPR_HTTP_ENDPOINT');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com');
        try {
            $found = $this->app([])->make(\Dapr\Bridge\Laravel\DaprServiceProvider::HTTP_CLIENT);
            $explicit = $this->app([
                'http_port' => '3501',
            ])->make(\Dapr\Bridge\Laravel\DaprServiceProvider::HTTP_CLIENT);

            self::assertSame('https://dapr.example.com', (string) $found->getConfig('base_uri'));
            self::assertSame('http://localhost:3501', (string) $explicit->getConfig('base_uri'));
        } finally {
            $previous === false ? putenv('DAPR_HTTP_ENDPOINT') : putenv('DAPR_HTTP_ENDPOINT=' . $previous);
        }
    }

    public function testActorsAsAListOfClassAndTypeGiveActorConfigByType(): void
    {
        $config = $this->actorConfig([
            'actors' => [
                ['class' => Counter::class, 'type' => 'Foo'],
                ['class' => Cart::class, 'type' => 'ShoppingCart'],
            ],
        ]);

        self::assertSame(Counter::class, $config->getActorClass('Foo'));
        self::assertSame(Cart::class, $config->getActorClass('ShoppingCart'));
        self::assertSame(['Foo', 'ShoppingCart'], $config->getSupportedActors());
    }

    public function testAnOmittedActorTypeIsTheShortClassName(): void
    {
        $config = $this->actorConfig(['actors' => [['class' => Counter::class]]]);

        self::assertSame(Counter::class, $config->getActorClass('Counter'));
        self::assertNull($config->getActorClass('Bridge'));
    }

    /**
     * @param array<string, mixed> $dapr
     */
    #[DataProvider('invalidActors')]
    public function testInvalidActorsAreRejectedWhenTheConfigIsResolved(array $dapr, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->actorConfig($dapr);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidActors(): iterable
    {
        yield 'duplicate type across classes' => [
            [
                'actors' => [['class' => Counter::class, 'type' => 'Foo'], ['class' => Cart::class, 'type' => 'Foo']],
            ],
            'dapr.actors: type "Foo"',
        ];
        yield 'legacy type-to-class map' => [['actors' => ['Foo' => Counter::class]], 'dapr.actors: entry "Foo"'];
        yield 'entry missing class' => [['actors' => [['type' => 'Foo']]], 'dapr.actors[0].class'];
        yield 'unknown class' => [['actors' => [['class' => 'No\Such\Actor']]], 'No\Such\Actor'];
    }

    public function testActorsConfigDurationsBecomeDateIntervals(): void
    {
        $config = $this->actorConfig(['actors_config' => [
            'idle_timeout' => 3600,
            'scan_interval' => 'PT30S',
            'drain_timeout' => '90',
        ]]);

        self::assertContainsOnlyInstancesOf(DateInterval::class, [
            $config->getIdleTimeout(),
            $config->getScanInterval(),
            $config->getDrainTimeout(),
        ]);
        self::assertSame(
            [
                'actorIdleTimeout' => '1h0m0s0us',
                'actorScanInterval' => '0h0m30s0us',
                'drainOngoingCallTimeout' => '0h1m30s0us',
            ],
            array_diff_key($config->jsonSerialize(), ['entities' => 1]),
        );
    }

    public function testKeepActiveReachesTheActorConfig(): void
    {
        self::assertFalse($this->actorConfig([])->keepsActive());
        self::assertTrue($this->actorConfig(['actors_config' => ['keep_active' => true]])->keepsActive());
    }

    public function testUnsetDurationsStayOut(): void
    {
        $config = $this->actorConfig(['actors_config' => ['idle_timeout' => null]]);

        self::assertNull($config->getIdleTimeout());
        self::assertSame(['entities' => []], $config->jsonSerialize());
    }

    #[DataProvider('invalidDurations')]
    public function testInvalidDurationsAreRejectedWhenTheConfigIsResolved(mixed $duration): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dapr.actors_config.scan_interval');

        $this->actorConfig(['actors_config' => ['scan_interval' => $duration]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDurations(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
        yield 'months' => ['P1M'];
        yield 'years' => ['P1Y'];
        yield 'text' => ['soon'];
        yield 'bool' => [true];
        yield 'float' => [1.5];
        yield 'array' => [[30]];
    }

    public function testReentrancyBecomesReentrantConfig(): void
    {
        $config = $this->actorConfig([
            'actors_config' => ['reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]],
        ]);

        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config->jsonSerialize()['reentrancy']);
    }

    public function testReentrancyWithoutADepthOnlyEnablesIt(): void
    {
        $config = $this->actorConfig(['actors_config' => ['reentrancy' => ['enabled' => true]]]);

        self::assertSame(['enabled' => true], $config->jsonSerialize()['reentrancy']);
    }

    #[DataProvider('disabledReentrancy')]
    public function testDisabledOrAbsentReentrancyIsLeftOut(array $actorsConfig): void
    {
        self::assertArrayNotHasKey(
            'reentrancy',
            $this->actorConfig(['actors_config' => $actorsConfig])->jsonSerialize(),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function disabledReentrancy(): iterable
    {
        yield 'absent' => [[]];
        yield 'null' => [['reentrancy' => null]];
        yield 'disabled' => [['reentrancy' => ['enabled' => false, 'max_stack_depth' => 8]]];
    }

    #[DataProvider('invalidReentrancy')]
    public function testInvalidReentrancyIsRejectedWhenTheConfigIsResolved(array $actorsConfig, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->actorConfig(['actors_config' => $actorsConfig]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidReentrancy(): iterable
    {
        yield 'zero depth' => [['reentrancy' => ['enabled' => true, 'max_stack_depth' => 0]], 'max_stack_depth'];
        yield 'non-array value' => [['reentrancy' => true], 'dapr.actors_config.reentrancy'];
        yield 'legacy key' => [['reentrant_config' => ['max_retries' => 3]], 'reentrant_config'];
    }

    public function testThePublishedNullReentrantConfigStaysAccepted(): void
    {
        $config = $this->actorConfig(['actors_config' => ['reentrant_config' => null]]);

        self::assertArrayNotHasKey('reentrancy', $config->jsonSerialize());
    }

    public function testSubscriptionsKeepHandlerRouteDeadLetterBulkAndMetadata(): void
    {
        $app = $this->app([
            'subscriptions' => [
                [
                    'pubsub_name' => 'orders-bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'handler' => \Dapr\Tests\Fixtures\Laravel\RecordingTopicHandler::class,
                    'metadata' => ['rawPayload' => true, 'disabled' => false, 'ttl' => 30, 'label' => 'orders'],
                    'dead_letter_topic' => 'orders-dead',
                    'bulk' => ['enabled' => true, 'max_messages_count' => 10, 'max_await_duration_ms' => 500],
                ],
                ['pubsub_name' => 'orders-bus', 'topic' => 'returns'],
                ['pubsub_name' => 'orders-bus', 'topic' => 'audit', 'bulk' => ['enabled' => false]],
            ],
        ]);

        $subscriptions = array_map(
            static fn($topic): \Dapr\PubSub\Subscription => $topic->subscription,
            $app->make(AppCallbacks::class)->topics(),
        );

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
            ],
            json_decode(json_encode($subscriptions, JSON_THROW_ON_ERROR), true),
        );
    }

    public function testTheCallbackRegistryHoldsTheConfiguredTopicsBindingsAndJobs(): void
    {
        $app = $this->app([
            'subscriptions' => [
                [
                    'pubsub_name' => 'bus',
                    'topic' => 'orders',
                    'handler' => \Dapr\Tests\Fixtures\Laravel\RecordingTopicHandler::class,
                ],
                ['pubsub_name' => 'bus', 'topic' => 'declared-only'],
            ],
            'bindings' => [['name' => 'cron', 'handler' => \Dapr\Tests\Fixtures\Laravel\RecordingBindingHandler::class]],
            'jobs' => [
                ['name' => 'nightly', 'handler' => \Dapr\Tests\Fixtures\Laravel\RecordingJobHandler::class],
                ['name' => '*', 'handler' => \Dapr\Tests\Fixtures\Laravel\RecordingAnyJobHandler::class],
            ],
        ]);

        $callbacks = $app->make(AppCallbacks::class);

        self::assertCount(2, $callbacks->topics());
        self::assertSame('/cron', $callbacks->bindings()[0]->route);
        self::assertSame(['nightly', null], array_map(static fn($job) => $job->name, $callbacks->jobs()));
    }

    #[DataProvider('invalidCallbacks')]
    public function testInvalidCallbackConfigIsRejectedWhenTheRegistryIsResolved(array $dapr, string $message): void
    {
        $app = $this->app($dapr);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $app->make(AppCallbacks::class);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidCallbacks(): iterable
    {
        yield 'subscription missing topic' => [
            ['subscriptions' => [['pubsub_name' => 'bus']]],
            'dapr.subscriptions[0].topic',
        ];
        yield 'binding missing handler' => [['bindings' => [['name' => 'cron']]], 'dapr.bindings[0].handler'];
        yield 'job missing name' => [['jobs' => [['handler' => 'x']]], 'dapr.jobs[0].name'];
        yield 'non-positive bulk limit' => [
            ['subscriptions' => [['pubsub_name' => 'bus', 'topic' => 't', 'bulk' => ['max_messages_count' => 0]]]],
            'maxMessagesCount',
        ];
    }

    public function testThePublishedConfigDeclaresTheKeysTheProviderReads(): void
    {
        $config = require __DIR__ . '/../../../src/Bridge/Laravel/Resources/config/dapr.php';

        foreach (['actors', 'actors_config', 'subscriptions', 'bindings', 'jobs', 'routes'] as $key) {
            self::assertArrayHasKey($key, $config);
        }
        self::assertArrayHasKey('reentrancy', $config['actors_config']);
        self::assertArrayNotHasKey('reentrant_config', $config['actors_config']);
        self::assertTrue($config['routes']['enabled']);
        self::assertSame([], $config['routes']['middleware']);
    }

    public function testThePublishedConfigDoesNotDeclareKeysNothingReads(): void
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../src/Bridge/Laravel/Resources/config/dapr.php';

        self::assertArrayNotHasKey('grpc_port', $config);
        self::assertArrayNotHasKey('log_level', $config);
        self::assertArrayNotHasKey('state', $config);
    }

    /**
     * @param array<string, mixed> $actorsConfig
     */
    #[DataProvider('mistypedActorsConfig')]
    public function testMistypedActorsConfigIsRejectedWithAnInvalidArgumentNamingTheKey(
        array $actorsConfig,
        string $key,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        $this->actorConfig(['actors_config' => $actorsConfig]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function mistypedActorsConfig(): iterable
    {
        yield 'string drain_enabled' => [['drain_enabled' => 'yes'], 'dapr.actors_config.drain_enabled'];
        yield 'string reminders_storage_partitions' => [
            ['reminders_storage_partitions' => '4'],
            'dapr.actors_config.reminders_storage_partitions',
        ];
        yield 'integer cache_class' => [['cache_class' => 1], 'dapr.actors_config.cache_class'];
    }

    /**
     * @param array<string, mixed> $dapr
     */
    private function actorConfig(array $dapr): ActorConfig
    {
        return $this->app($dapr)->make(ActorConfig::class);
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
