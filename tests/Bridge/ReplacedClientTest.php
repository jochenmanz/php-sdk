<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use Closure;
use Dapr\Actors\ActorProxy;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use Dapr\Tests\Fixtures\AppCallback\CallbackActorApi;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Tests\Fixtures\Laravel\Application;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[StateStore('statestore')]
final class ReplacedClientCart
{
    public int $count = 0;
}

/**
 * The guide tells applications to put the client of a `FakeSidecar` into the container for their tests. Everything that
 * calls the sidecar must then use it.
 */
final class ReplacedClientTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const array ACTORS = [['class' => CallbackActor::class, 'type' => 'CallbackActor']];

    private static ?SymfonyBridgeKernel $kernel = null;

    #[\Override]
    protected function tearDown(): void
    {
        self::$kernel?->cleanUp();
        self::$kernel = null;
    }

    /** @return iterable<string, array{Closure(DaprClient): ContainerInterface, string}> */
    public static function containers(): iterable
    {
        yield 'Laravel' => [static function (DaprClient $client): ContainerInterface {
            $app = new Application(['dapr' => ['actors' => self::ACTORS, 'actor_proxy_cache_dir' => sys_get_temp_dir()]]);
            $provider = new DaprServiceProvider($app);
            $provider->register();
            $provider->boot(); // creates the app handler for its routes
            $app->make(ActorProxy::class);
            $app->make(StateManager::class);
            $app->instance(DaprClient::class, $client);

            return $app;
        }, ''];
        yield 'Symfony' => [static function (DaprClient $client): ContainerInterface {
            $kernel = self::$kernel = new SymfonyBridgeKernel(
                ['actors' => self::ACTORS],
                static function (ContainerBuilder $container): void {
                    $container->register(DaprClient::class, DaprClient::class)->setSynthetic(true)->setPublic(true);
                    foreach ([StateHandler::class, DaprAppHandler::class, ActorProxy::class, StateManager::class] as $service) {
                        $container->setAlias("test.{$service}", $service)->setPublic(true);
                    }
                },
            );
            $kernel->boot();
            $kernel->getContainer()->set(DaprClient::class, $client);

            return $kernel->getContainer();
        }, 'test.'];
    }

    /** @param Closure(DaprClient): ContainerInterface $container */
    #[DataProvider('containers')]
    public function testHandlersAndActorsUseTheReplacedClient(Closure $container, string $prefix): void
    {
        $sidecar = new FakeSidecar()->respond('POST', '/v1.0/actors/CallbackActor/other/method/whoAmI', 'other');
        $services = $container($sidecar->client());

        $services->get($prefix . StateHandler::class)->save('statestore', new StateItem('a', 1));
        $answer = $services->get($prefix . DaprAppHandler::class)->handle(new ServerRequest(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));

        self::assertSame('"other"', (string) $answer->getBody());
        self::assertSame(
            ['/v1.0/state/statestore', '/v1.0/actors/CallbackActor/other/method/whoAmI'],
            array_map(static fn(RecordedRequest $request): string => $request->path, $sidecar->requests),
        );
        self::assertSame(['turn-1'], (array) $sidecar->requests[1]->headers['dapr-reentrancy-id']);

        $services->get($prefix . DaprAppHandler::class)->handle(new ServerRequest('PUT', '/actors/CallbackActor/a1/method/bump'));
        self::assertSame('/v1.0/actors/CallbackActor/a1/state', array_last($sidecar->requests)->path, 'state of an actor');
        $proxy = $services->get($prefix . ActorProxy::class)->get(CallbackActorApi::class, 'other', 'CallbackActor');
        self::assertSame('other', $proxy->whoAmI());
        $calls = count($sidecar->requests);
        $services->get($prefix . StateManager::class)->loadObject(new ReplacedClientCart());
        self::assertCount($calls + 1, $sidecar->requests);
    }

    public function testALoggerOfSymfonyMayUseTheClientItself(): void
    {
        self::$kernel = new SymfonyBridgeKernel([], static function (ContainerBuilder $container): void {
            $container->register('logger', PublishingLogger::class)->addArgument(new Reference(PubSubHandler::class));
            $container->setAlias('test.logger', 'logger')->setPublic(true);
        });
        self::$kernel->boot();

        self::assertInstanceOf(PublishingLogger::class, self::$kernel->getContainer()->get('test.logger'));
    }

    public function testALoggerOfLaravelMayUseTheClientItself(): void
    {
        $app = new Application(['dapr' => []]);
        $app->forgetInstance(LoggerInterface::class);
        $app->singleton(LoggerInterface::class, PublishingLogger::class);
        $provider = new DaprServiceProvider($app);
        $provider->register();
        $provider->boot();

        self::assertInstanceOf(PublishingLogger::class, $app->make(LoggerInterface::class));
    }
}

final class PublishingLogger extends NullLogger
{
    public function __construct(
        public readonly PubSubHandler $pubsub,
    ) {}
}
