<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Bridge\Laravel\LaravelObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Dapr\Tests\Fixtures\ClockService;
use Dapr\Tests\Fixtures\FixedClock;
use Dapr\Tests\Fixtures\ActorClass;
use Dapr\Tests\Fixtures\Laravel\Application;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class LaravelObjectFactoryTest extends TestCase
{
    public function testRuntimeArgumentsOverrideConstructorParameters(): void
    {
        $container = new Container();
        $container->bind(ClockService::class, FixedClock::class);

        $widget = new LaravelObjectFactory($container)->make(ClockedWidget::class, ['id' => 'a-1', 'suffix' => 'custom']);

        self::assertSame('a-1', $widget->id);
        self::assertSame('custom', $widget->suffix);
    }

    public function testClassTypedParameterCanBeOverriddenByName(): void
    {
        $container = new Container();
        $container->bind(ClockService::class, FixedClock::class);
        $explicit = new FixedClock();

        $widget = new LaravelObjectFactory($container)->make(ClockedWidget::class, ['id' => 'a-1', 'clock' => $explicit]);

        self::assertSame($explicit, $widget->clock);
    }

    public function testBoundDependenciesAreResolvedFromTheContainer(): void
    {
        $clock = new FixedClock();
        $container = new Container();
        $container->instance(ClockService::class, $clock);

        $widget = new LaravelObjectFactory($container)->make(ClockedWidget::class, ['id' => 'a-1']);

        self::assertSame($clock, $widget->clock);
    }

    public function testBindingResolutionFailureBecomesObjectCreationFailed(): void
    {
        $factory = new LaravelObjectFactory(new Container());

        try {
            $factory->make(ClockedWidget::class, ['id' => 'a-1']);
            self::fail('An unbound interface must be rejected');
        } catch (ObjectCreationFailed $exception) {
            self::assertInstanceOf(BindingResolutionException::class, $exception->getPrevious());
        }
    }

    public function testProviderResolvesObjectFactoryToTheLaravelAdapter(): void
    {
        $app = $this->registerActors();

        self::assertInstanceOf(LaravelObjectFactory::class, $app->make(ObjectFactory::class));
        self::assertSame($app->make(ObjectFactory::class), $app->make(ObjectFactory::class));
    }

    public function testActorRuntimeBuildsActorAndStateThroughTheContainer(): void
    {
        $app = $this->registerActors();
        $http = new MockHandler([new Response(204)]);
        $app->instance(
            ActorHandler::class,
            new ActorHandler(
                new \Dapr\Client\Transport\GuzzleTransport(new Client(['handler' => HandlerStack::create($http)])),
                new ReentrancyTokenContext(),
            ),
        );
        $app->instance(LoggerInterface::class, new NullLogger());
        $runtime = $app->make(ActorRuntime::class);

        $result = $runtime->resolveActor(
            new ActorReference('laravel-1', 'TestActor'),
            fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value'),
        );

        self::assertSame(['new value'], $result);
        self::assertCount(0, $http, 'No state commit request should be sent');
    }

    private function registerActors(): Application
    {
        $app = new Application(['dapr' => [
            'actors' => [['class' => ActorClass::class, 'type' => 'TestActor']],
            'actors_config' => ['cache_class' => MemoryCache::class],
        ]]);
        new DaprServiceProvider($app)->register();

        return $app;
    }
}
