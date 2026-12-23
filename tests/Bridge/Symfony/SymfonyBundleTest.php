<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony;

use Dapr\Actors\ActorConfig;
use Dapr\Client\DaprClient;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeActor;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Tests\Fixtures\Symfony\SymfonyPlainActor;
use DateInterval;
use DateTimeImmutable;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

// @mago-expect lint:too-many-methods — one test per configuration rule of the bundle
interface SymfonyCounterClient
{
    public function get(): int;
}

interface SymfonyDebugCounterClient
{
    public function get(): int;
}

class SymfonyBundleTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    /** @var list<SymfonyBridgeKernel> */
    private array $kernels = [];

    #[\Override]
    protected function tearDown(): void
    {
        array_map(static fn(SymfonyBridgeKernel $kernel) => $kernel->cleanUp(), $this->kernels);
        $this->kernels = [];
    }

    public function testBundleLoadsTheExtensionIntoARealKernel(): void
    {
        $container = $this->boot([]);

        self::assertInstanceOf(DaprClient::class, $container->get('test.client'));
        self::assertTrue($container->hasParameter('dapr.http_port'));
    }

    public function testUnsetHttpPortUsesTheSidecarDefault(): void
    {
        $previous = getenv('DAPR_HTTP_PORT');
        $server = $_SERVER['DAPR_HTTP_PORT'] ?? null;
        $env = $_ENV['DAPR_HTTP_PORT'] ?? null;
        putenv('DAPR_HTTP_PORT');
        unset($_SERVER['DAPR_HTTP_PORT'], $_ENV['DAPR_HTTP_PORT']);
        try {
            $kernel = new SymfonyBridgeKernel([], static function (ContainerBuilder $container): void {
                $container->setAlias('test.http_client', 'dapr.http_client')->setPublic(true);
            });
            $this->kernels[] = $kernel;
            $kernel->boot();

            self::assertSame(
                'http://localhost:3500',
                (string) $kernel->getContainer()->get('test.http_client')->getConfig('base_uri'),
            );
        } finally {
            $previous === false ? putenv('DAPR_HTTP_PORT') : putenv('DAPR_HTTP_PORT=' . $previous);
            if ($server !== null) {
                $_SERVER['DAPR_HTTP_PORT'] = $server;
            }
            if ($env !== null) {
                $_ENV['DAPR_HTTP_PORT'] = $env;
            }
        }
    }

    public function testOperationsOverGrpcUseTheContainersTransportAndTheClientSettings(): void
    {
        $kernel = new SymfonyBridgeKernel(
            ['client' => ['timeout' => 7, 'connect_timeout' => 1.5]],
            static function (ContainerBuilder $container): void {
                $container->setAlias('test.rpc', \Dapr\Client\Transport\RpcTransport::class)->setPublic(true);
                $container->setAlias('test.client', \Dapr\Client\DaprClient::class)->setPublic(true);
            },
        );
        $this->kernels[] = $kernel;
        $kernel->boot();
        $rpc = $kernel->getContainer()->get('test.rpc');
        self::assertEquals(
            new \Dapr\Client\Transport\GrpcTransport(\Dapr\Client\SidecarConfig::fromEnvironment(), 7.0, 1.5),
            $rpc,
        );

        $client = $kernel->getContainer()->get('test.client');
        foreach ([$client->actor, $client->jobs, $client->workflow] as $handler) {
            self::assertSame($rpc, new ReflectionProperty($handler, 'rpc')->getValue($handler));
        }
    }

    public function testTheSidecarClientCarryingTheApiTokenIsNotTheAppsGuzzleClient(): void
    {
        $registered = [];
        $kernel = new SymfonyBridgeKernel([], static function (ContainerBuilder $container) use (&$registered): void {
            $container->addCompilerPass(new class($registered) implements
                \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
                /** @param array<string, bool> $registered */
                public function __construct(
                    private array &$registered,
                ) {}

                public function process(ContainerBuilder $container): void
                {
                    foreach ([
                        \GuzzleHttp\Client::class,
                        \GuzzleHttp\ClientInterface::class,
                        'dapr.http_client',
                    ] as $id) {
                        $this->registered[$id] = $container->has($id);
                    }
                }
            });
        });
        $this->kernels[] = $kernel;
        $kernel->boot();

        self::assertSame(
            [
                \GuzzleHttp\Client::class => false,
                \GuzzleHttp\ClientInterface::class => false,
                'dapr.http_client' => true,
            ],
            $registered,
        );
    }

    public function testUnsetHttpPortHonoursTheSidecarEndpoint(): void
    {
        $previous = getenv('DAPR_HTTP_ENDPOINT');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com');
        try {
            $kernel = new SymfonyBridgeKernel([], static function (ContainerBuilder $container): void {
                $container->setAlias('test.http_client', 'dapr.http_client')->setPublic(true);
            });
            $this->kernels[] = $kernel;
            $kernel->boot();

            self::assertSame(
                'https://dapr.example.com',
                (string) $kernel->getContainer()->get('test.http_client')->getConfig('base_uri'),
            );
        } finally {
            $previous === false ? putenv('DAPR_HTTP_ENDPOINT') : putenv('DAPR_HTTP_ENDPOINT=' . $previous);
        }
    }

    public function testKernelDumpsTheContainerWithEveryOptionSet(): void
    {
        $kernel = $this->kernel([
            'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo']],
            'actors_config' => [
                'idle_timeout' => 3600,
                'scan_interval' => 'PT30S',
                'drain_timeout' => 'PT1M',
                'drain_enabled' => true,
                'reminders_storage_partitions' => 3,
                'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
            ],
            'subscriptions' => [
                [
                    'pubsub_name' => 'bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'handler' => 'app.topic_handler',
                    'metadata' => ['rawPayload' => true],
                    'dead_letter_topic' => 'dead',
                    'bulk' => ['enabled' => true, 'max_messages_count' => 10, 'max_await_duration_ms' => 500],
                ],
            ],
            'bindings' => [['name' => 'cron', 'handler' => 'app.binding_handler', 'route' => '/tick']],
            'jobs' => [
                ['name' => 'nightly', 'handler' => 'app.job_handler'],
                ['name' => '*', 'handler' => 'app.any_job_handler'],
            ],
        ]);
        $kernel->boot();

        $dumped = glob($kernel->getCacheDir() . '/Container*/*.php') ?: [];
        self::assertNotSame([], $dumped, 'the kernel writes the dumped container');
        self::assertInstanceOf(ActorConfig::class, $kernel->getContainer()->get('test.actor_config'));
    }

    public function testClientSettingsReachTheHttpClient(): void
    {
        $container = $this->boot(['client' => [
            'timeout' => 7,
            'connect_timeout' => 1.5,
            'retries' => 2,
            'log_calls' => true,
        ]]);
        $http = $container->get('test.http_client');

        self::assertSame(7.0, $http->getConfig('timeout'));
        self::assertSame(1.5, $http->getConfig('connect_timeout'));
        self::assertInstanceOf(\GuzzleHttp\HandlerStack::class, $http->getConfig('handler'));
    }

    public function testActorProxiesLiveInTheKernelCacheAndAreWarmedThere(): void
    {
        $kernel = $this->kernel(['actor_proxies' => [SymfonyCounterClient::class]], debug: false);
        $kernel->boot();
        $proxyDir = $kernel->getCacheDir() . '/dapr/proxies';

        self::assertSame(
            [],
            new \Dapr\Bridge\Symfony\Internal\ActorProxyCacheWarmer([SymfonyCounterClient::class], $proxyDir)->warmUp(
                $kernel->getCacheDir(),
            ),
        );
        self::assertCount(1, glob($proxyDir . '/*.php') ?: []);

        $proxy = $kernel->getContainer()->get('test.actor_proxy')->get(SymfonyCounterClient::class, '1', 'Counter');
        self::assertInstanceOf(SymfonyCounterClient::class, $proxy);
        self::assertCount(1, glob($proxyDir . '/*.php') ?: [], 'Proxy should load from the warmed file');
    }

    public function testAWarmUpThatCannotUseTheDirectoryWarnsAndGeneratesNothing(): void
    {
        $directory = sys_get_temp_dir() . '/dapr-open-' . bin2hex(random_bytes(4));
        mkdir($directory);
        chmod($directory, 0o777);
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->warnings[] = "{$level}: {$context['message']}";
            }
        };
        try {
            new \Dapr\Bridge\Symfony\Internal\ActorProxyCacheWarmer([SymfonyCounterClient::class], $directory, $logger)->warmUp('');

            self::assertCount(1, $logger->warnings);
            self::assertStringStartsWith('warning: ', $logger->warnings[0]);
            self::assertStringContainsString($directory, $logger->warnings[0]);
            self::assertSame([], glob($directory . '/*') ?: []);
        } finally {
            rmdir($directory);
        }
    }

    public function testInDebugModeProxiesWorkAlthoughTheRuntimeMakesTheKernelCacheWorldWritable(): void
    {
        $kernel = $this->kernel(['actor_proxies' => [SymfonyCounterClient::class]]);
        $umask = umask(0); // as Symfony's runtime does in debug mode
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $warmer = $container->get('test.proxy_warmer');
            $warmer->warmUp($kernel->getCacheDir());
            $proxy = $container->get('test.actor_proxy')->get(SymfonyDebugCounterClient::class, '1', 'Counter');
        } finally {
            umask($umask);
        }

        self::assertInstanceOf(SymfonyDebugCounterClient::class, $proxy);
        self::assertSame([], glob($kernel->getCacheDir() . '/dapr/proxies/*') ?: [], 'No executable file should be written there');
    }

    public function testActorTypeComesFromConfigAndDefaultsToTheShortClassName(): void
    {
        $actors = $this->boot([
            'actors' => [
                ['class' => SymfonyBridgeActor::class, 'type' => 'Foo'],
                ['class' => SymfonyPlainActor::class],
            ],
        ])->get('test.actor_config');

        self::assertSame(SymfonyBridgeActor::class, $actors->getActorClass('Foo'));
        self::assertSame(SymfonyPlainActor::class, $actors->getActorClass('SymfonyPlainActor'));
        self::assertSame(['Foo', 'SymfonyPlainActor'], $actors->getSupportedActors());
    }

    public function testKeepActiveReachesTheActorConfig(): void
    {
        self::assertFalse($this->boot([])->get('test.actor_config')->keepsActive());
        self::assertTrue(
            $this->boot(['actors_config' => ['keep_active' => true]])->get('test.actor_config')->keepsActive(),
        );
    }

    public function testDurationsBecomeDateIntervals(): void
    {
        $config = $this->boot([
            'actors_config' => ['idle_timeout' => '3600', 'scan_interval' => 'PT30S', 'drain_timeout' => 'P1DT2H'],
        ])->get('test.actor_config');

        self::assertSame(
            [
                'actorIdleTimeout' => '1h0m0s0us',
                'actorScanInterval' => '0h0m30s0us',
                'drainOngoingCallTimeout' => '26h0m0s0us',
            ],
            array_intersect_key(
                $config->jsonSerialize(),
                array_flip(['actorIdleTimeout', 'actorScanInterval', 'drainOngoingCallTimeout']),
            ),
        );
        self::assertSame(3600, $this->seconds($config->getIdleTimeout()));
    }

    public function testReentrancyReachesTheDaprConfigDocument(): void
    {
        $config = $this->boot(['actors_config' => ['reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]]])->get(
            'test.actor_config',
        )->jsonSerialize();

        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config['reentrancy']);
    }

    public function testDisabledOrAbsentReentrancyIsOmitted(): void
    {
        foreach ([[], ['reentrancy' => ['enabled' => false, 'max_stack_depth' => 8]]] as $actorsConfig) {
            $config = $this->boot(['actors_config' => $actorsConfig])->get('test.actor_config')->jsonSerialize();

            self::assertArrayNotHasKey('reentrancy', $config);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'zero seconds' => [['actors_config' => ['idle_timeout' => 0]], 'dapr.actors_config.idle_timeout'];
        yield 'invalid duration string' => [
            ['actors_config' => ['scan_interval' => 'soon']],
            'dapr.actors_config.scan_interval',
        ];
        yield 'months in a duration' => [
            ['actors_config' => ['drain_timeout' => 'P1M']],
            'dapr.actors_config.drain_timeout',
        ];
        yield 'missing stack depth' => [
            ['actors_config' => ['reentrancy' => ['enabled' => true, 'max_stack_depth' => 0]]],
            'max_stack_depth',
        ];
        yield 'removed reentrant_config key' => [
            ['actors_config' => ['reentrant_config' => ['max_retries' => 3]]],
            'reentrant_config',
        ];
        yield 'nonexistent actor class' => [
            ['actors' => [['class' => 'App\\NoSuchActor']]],
            'NoSuchActor" does not exist',
        ];
        yield 'duplicate actor type' => [
            [
                'actors' => [
                    ['class' => SymfonyBridgeActor::class, 'type' => 'A'],
                    ['class' => SymfonyPlainActor::class, 'type' => 'A'],
                ],
            ],
            'A',
        ];
        yield 'subscription missing pubsub_name' => [['subscriptions' => [['topic' => 'orders']]], 'pubsub_name'];
        yield 'zero bulk limit' => [
            ['subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'o', 'bulk' => ['max_messages_count' => 0]]]],
            'max_messages_count',
        ];
        yield 'binding missing handler' => [['bindings' => [['name' => 'cron']]], 'handler'];
        yield 'job missing name' => [['jobs' => [['handler' => 'app.job_handler']]], 'name'];
        yield 'grpc_port option' => [['grpc_port' => '50002'], 'grpc_port'];
        yield 'log_level option' => [['log_level' => 'debug'], 'log_level'];
        yield 'state option' => [['state' => ['default_store' => 'statestore']], 'state'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationFailsWhenTheContainerIsBuilt(array $config, string $mentions): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($mentions);

        $this->kernel($config)->boot();
    }

    public function testAHandlerThatIsNoServiceFailsWhenTheContainerIsBuilt(): void
    {
        $this->expectExceptionMessage('app.missing');

        $this->kernel(['jobs' => [['name' => 'x', 'handler' => 'app.missing']]])->boot();
    }

    public function testConfiguredSubscriptionsBuildWithEveryOption(): void
    {
        $container = $this->boot([
            'subscriptions' => [
                [
                    'pubsub_name' => 'bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'metadata' => ['rawPayload' => true, 'disabled' => false, 'ttl' => 30, 'label' => 'orders'],
                    'dead_letter_topic' => 'dead',
                    'bulk' => ['max_messages_count' => 10, 'max_await_duration_ms' => 500],
                ],
                ['pubsub_name' => 'bus', 'topic' => 'a b'],
            ],
        ]);
        $response = $container->get('test.app_handler')->handle(new ServerRequest('GET', '/dapr/subscribe'));

        self::assertSame(
            [
                [
                    'pubsubname' => 'bus',
                    'topic' => 'orders',
                    'route' => '/orders',
                    'metadata' => ['rawPayload' => 'true', 'disabled' => 'false', 'ttl' => '30', 'label' => 'orders'],
                    'deadLetterTopic' => 'dead',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 10, 'maxAwaitDurationMs' => 500],
                ],
                ['pubsubname' => 'bus', 'topic' => 'a b', 'route' => '/dapr/pubsub/bus/a%20b'],
            ],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testSubscriptionsMayHaveKeysAndNumericNames(): void
    {
        $response = $this->boot(['subscriptions' => ['orders' => ['pubsub_name' => 'bus', 'topic' => 123]]])
            ->get('test.app_handler')
            ->handle(new ServerRequest('GET', '/dapr/subscribe'));

        self::assertSame(
            '[{"pubsubname":"bus","topic":"123","route":"/dapr/pubsub/bus/123"}]',
            str_replace('\/', '/', (string) $response->getBody()),
        );
    }

    public function testAnEmptyEnvironmentVariableLeavesAnOptionalSettingUnset(): void
    {
        $_ENV['BUNDLE_TEST_EMPTY'] = '';
        try {
            $response = $this->boot(['subscriptions' => [[
                'pubsub_name' => 'bus',
                'topic' => 'orders',
                'dead_letter_topic' => '%env(BUNDLE_TEST_EMPTY)%',
            ]]])->get('test.app_handler')->handle(new ServerRequest('GET', '/dapr/subscribe'));

            self::assertSame(
                [['pubsubname' => 'bus', 'topic' => 'orders', 'route' => '/dapr/pubsub/bus/orders']],
                json_decode((string) $response->getBody(), true),
            );
        } finally {
            unset($_ENV['BUNDLE_TEST_EMPTY']);
        }
    }

    public function testWorkflowNamesMayBeNumbers(): void
    {
        $handler = $this->boot(['activities' => ['123' => 'app.job_handler'], 'workflows' => ['456' => 'app.job_handler']])
            ->get('test.app_handler');

        self::assertContains('/dapr/workflow/work-item', array_column($handler->routes(), 'path'));
    }

    /**
     * @param array<string, mixed> $dapr
     */
    private function kernel(array $dapr, bool $debug = true): SymfonyBridgeKernel
    {
        $kernel = new SymfonyBridgeKernel($dapr, static function (ContainerBuilder $container): void {
            foreach ([
                'client' => DaprClient::class,
                'actor_config' => ActorConfig::class,
                'app_handler' => \Dapr\AppCallback\DaprAppHandler::class,
                'actor_proxy' => \Dapr\Actors\ActorProxy::class,
                'http_client' => 'dapr.http_client',
                'proxy_warmer' => \Dapr\Bridge\Symfony\Internal\ActorProxyCacheWarmer::class,
            ] as $alias => $id) {
                $container->setAlias("test.{$alias}", $id)->setPublic(true);
            }
        }, $debug);

        return $this->kernels[] = $kernel;
    }

    /**
     * @param array<string, mixed> $dapr
     */
    private function boot(array $dapr): ContainerInterface
    {
        $kernel = $this->kernel($dapr);
        $kernel->boot();

        return $kernel->getContainer();
    }

    private function seconds(DateInterval $interval): int
    {
        return new DateTimeImmutable('@0')->add($interval)->getTimestamp();
    }
}
