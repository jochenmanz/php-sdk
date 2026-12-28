<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony;

use Dapr\Actors\ActorConfig;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Client\SidecarConfig;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeActor;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Tests\Fixtures\Symfony\SymfonyPlainActor;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

interface SymfonyCounterClient
{
    public function get(): int;
}

interface SymfonyDebugCounterClient
{
    public function get(): int;
}

#[Subscription('bus', 'orders')]
final class ClaimsToHandle {}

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
        unset($_ENV['BUNDLE_TEST_EMPTY']);
    }

    public function testClientSettingsReachBothTransports(): void
    {
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com');
        $container = $this->boot(['client' => ['timeout' => 7, 'connect_timeout' => 1.5, 'retries' => 2]]);

        self::assertSame(
            ['endpoint' => 'https://dapr.example.com', 'timeout' => 7000, 'connectTimeout' => 1500, 'retries' => 2],
            array_diff_key($container->get('test.transport')->__debugInfo(), ['apiToken' => true]),
        );
        self::assertEquals(new GrpcTransport(SidecarConfig::fromEnvironment(), 7.0, 1.5), $container->get('test.rpc'));
    }

    public function testActorProxiesLiveInTheKernelCacheAndAreWarmedThere(): void
    {
        $kernel = $this->kernel(['actor_proxies' => [SymfonyCounterClient::class]], debug: false);
        $kernel->boot();
        $proxyDir = $kernel->getCacheDir() . '/dapr/proxies';

        $kernel->getContainer()->get('test.proxy_warmer')->warmUp($kernel->getCacheDir());
        self::assertCount(1, glob($proxyDir . '/*.php') ?: []);

        $proxy = $kernel->getContainer()->get('test.actor_proxy')->get(SymfonyCounterClient::class, '1', 'Counter');
        self::assertInstanceOf(SymfonyCounterClient::class, $proxy);
        $file = (string) new \ReflectionClass($proxy)->getFileName();
        self::assertSame(realpath($proxyDir), dirname($file), 'Proxy should load from the warmed file');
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

    public function testDaprIsToldTheConfiguredActorsAndTheirSettings(): void
    {
        $response = $this->boot([
            'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo'], ['class' => SymfonyPlainActor::class]],
            'actors_config' => [
                'idle_timeout' => '3600',
                'scan_interval' => 'PT30S',
                'drain_timeout' => 'P1DT2H',
                'drain_enabled' => true,
                'reminders_storage_partitions' => 3,
                'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
            ],
        ])->get('test.app_handler')->handle(new ServerRequest('GET', '/dapr/config'));

        self::assertEquals([
            'entities' => ['Foo', 'SymfonyPlainActor'],
            'actorIdleTimeout' => '1h0m0s0us',
            'actorScanInterval' => '0h0m30s0us',
            'drainOngoingCallTimeout' => '26h0m0s0us',
            'drainRebalancedActors' => true,
            'remindersStoragePartitions' => 3,
            'reentrancy' => ['enabled' => true, 'maxStackDepth' => 8],
        ], json_decode((string) $response->getBody(), true));
    }

    public function testSettingsThatAreOffAreLeftToDapr(): void
    {
        $response = $this->boot(['actors_config' => ['reentrancy' => ['enabled' => false, 'max_stack_depth' => 8]]])
            ->get('test.app_handler')
            ->handle(new ServerRequest('GET', '/dapr/config'));

        self::assertSame('{"entities":[]}', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'zero seconds' => [['actors_config' => ['idle_timeout' => 0]], 'dapr.actors_config.idle_timeout'];
        yield 'missing stack depth' => [
            ['actors_config' => ['reentrancy' => ['enabled' => true, 'max_stack_depth' => 0]]],
            'max_stack_depth',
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
        yield 'binding missing handler' => [['bindings' => [['name' => 'cron']]], 'handler'];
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

    public function testAClassThatOnlyClaimsToHandleATopicFailsWhenTheContainerIsBuilt(): void
    {
        $kernel = new SymfonyBridgeKernel([], static function (ContainerBuilder $container): void {
            $container->register(ClaimsToHandle::class, ClaimsToHandle::class)->addTag('dapr.topic_handler');
        });
        $this->kernels[] = $kernel;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(ClaimsToHandle::class);
        $kernel->boot();
    }

    /** With several processes, an actor that stays in memory may work with an old state. */
    public function testActorsStayInMemoryOnlyIfConfigured(): void
    {
        self::assertFalse($this->boot([])->get('test.actor_config')->keepsActive());
        self::assertTrue($this->boot(['actors_config' => ['keep_active' => true]])->get('test.actor_config')->keepsActive());
    }

    public function testDaprIsToldTheConfiguredSubscriptionsWithEveryOption(): void
    {
        $_ENV['BUNDLE_TEST_EMPTY'] = '';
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
                'with a key' => ['pubsub_name' => 'bus', 'topic' => 123, 'dead_letter_topic' => '%env(BUNDLE_TEST_EMPTY)%'],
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
                ['pubsubname' => 'bus', 'topic' => '123', 'route' => '/dapr/pubsub/bus/123'],
            ],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * @param array<string, mixed> $dapr
     */
    private function kernel(array $dapr, bool $debug = true): SymfonyBridgeKernel
    {
        $kernel = new SymfonyBridgeKernel($dapr, static function (ContainerBuilder $container): void {
            foreach ([
                'actor_config' => ActorConfig::class,
                'app_handler' => \Dapr\AppCallback\DaprAppHandler::class,
                'actor_proxy' => \Dapr\Actors\ActorProxy::class,
                'transport' => \Dapr\Client\Internal\Transport\SidecarTransport::class,
                'rpc' => \Dapr\Client\Internal\Transport\RpcTransport::class,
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
}
