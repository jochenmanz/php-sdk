<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Tests\Bridge\WorkflowBridgeTest;
use Dapr\Tests\Fixtures\Laravel\AppFormController;
use Dapr\Tests\Fixtures\Laravel\AppPageController;
use Dapr\Tests\Fixtures\Laravel\Counter;
use Dapr\Tests\Fixtures\Laravel\RecordingAnyJobHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/**
 * The provider inside a real Laravel application: registered as an app's `bootstrap/providers.php` does, with the app's
 * own `config/dapr.php`, and booted by Foundation, so the routes file loads after it. Requests go through the real HTTP
 * kernel with the real `web` group, whose CSRF middleware is active.
 *
 * Laravel's CSRF middleware steps aside when the environment is `testing`, so the tests run as `local`, the way the
 * sidecar finds a deployed app.
 */
class LaravelFoundationTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const string EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [DaprServiceProvider::class];
    }

    /**
     * Sets up what an app's `config/` directory holds, after the config loads and before the providers register: the
     * provider merges the package defaults in `register()`, underneath the app's own `config/dapr.php`. Testbench's
     * `defineEnvironment()` runs after `register()`, which would replace the merged defaults.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    #[\Override]
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app->instance('env', 'local');
        $app['config']->set('dapr', [
            'actors' => [['class' => Counter::class, 'type' => 'Foo']],
            'actors_config' => ['idle_timeout' => 3600, 'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]],
            'subscriptions' => [
                ['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => RecordingTopicHandler::class],
            ],
            'bindings' => [['name' => 'cron', 'handler' => RecordingBindingHandler::class]],
            'jobs' => [
                ['name' => 'nightly', 'handler' => RecordingJobHandler::class],
                ['name' => '*', 'handler' => RecordingAnyJobHandler::class],
            ],
        ]);
        $app->singleton(RecordingTopicHandler::class);
        $app->singleton(RecordingJobHandler::class);
        $app->singleton(RecordingAnyJobHandler::class);
    }

    /**
     * @param \Illuminate\Routing\Router $router
     */
    #[\Override]
    protected function defineWebRoutes($router): void
    {
        $router->post('/app/form', AppFormController::class);
        $router->get('/{page}', AppPageController::class);
    }

    /** Sentry and other error trackers learn of an exception only there. */
    public function testTheExceptionHandlerOfTheAppGetsWhatAHandlerThrows(): void
    {
        $reported = [];
        $handler = $this->app->make(ExceptionHandler::class);
        $handler->reportable(static function (\DomainException $failure) use (&$reported): false {
            $reported[] = $failure->getMessage();

            return false; // logged nowhere else
        });
        $this->app->bind(RecordingJobHandler::class, static fn(): never => throw new \DomainException('no such report'));

        $response = $this->sidecarPost('/job/nightly', '{}', 'application/json');

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['no such report'], $reported);
    }

    public function testABrokenExceptionHandlerDoesNotChangeTheAnswer(): void
    {
        $this->app->make(ExceptionHandler::class)->reportable(static fn(\DomainException $_): never => throw new \RuntimeException('tracker is down'));
        $this->app->bind(RecordingJobHandler::class, static fn(): never => throw new \DomainException('no such report'));

        $answer = $this->sidecarPost('/job/nightly', '{}', 'application/json');

        self::assertSame(500, $answer->getStatusCode());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $answer->getContent(), 'Laravel itself also answers 500');
    }

    public function testASidecarPostWithoutATokenReachesTheHandlerWhileTheWebRouteIsRefused(): void
    {
        self::assertSame(419, $this->call('POST', '/app/form')->getStatusCode());

        $topic = $this->sidecarPost('/dapr/pubsub/bus/orders', self::EVENT, 'application/cloudevents+json');
        $job = $this->sidecarPost('/job/x', '{"data":"x"}', 'application/json');

        self::assertSame(200, $topic->getStatusCode());
        self::assertSame('{"status":"SUCCESS"}', $topic->getContent());
        self::assertSame(200, $job->getStatusCode());
        self::assertCount(1, $this->app->make(RecordingTopicHandler::class)->events);
        self::assertSame(
            ['x'],
            array_map(static fn($job) => $job->name, $this->app->make(RecordingAnyJobHandler::class)->events),
        );
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProviderExternal(WorkflowBridgeTest::class, 'commandOptions')]
    public function testTheCommandsPassTheirOptionsToTheWorker(string $name, array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->withoutMockingConsoleOutput()->artisan($name, $options);
    }

    public function testTheCatchAllDoesNotShadowTheDaprRoutes(): void
    {
        $config = $this->call('GET', '/dapr/config');

        self::assertSame(200, $this->call('GET', '/healthz')->getStatusCode());
        self::assertSame('', $this->call('GET', '/healthz')->getContent());
        self::assertSame(['Foo'], json_decode((string) $config->getContent(), true)['entities']);
        self::assertSame(200, $this->call('OPTIONS', '/cron')->getStatusCode());
        self::assertSame('app page about', $this->call('GET', '/about')->getContent());
    }

    public function testEncodedSlashesReachTheHandlerThroughTheKernel(): void
    {
        $actor = $this->call(
            'PUT',
            '/actors/Foo/x%2Fy/method/run',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}',
        );
        $job = $this->sidecarPost('/job/a%2Fb', '{"data":"n"}', 'application/json');

        self::assertSame('"x\/y"', $actor->getContent());
        self::assertSame(200, $job->getStatusCode());
        self::assertSame(
            ['a/b'],
            array_map(static fn($job) => $job->name, $this->app->make(RecordingAnyJobHandler::class)->events),
        );
    }

    private function sidecarPost(string $uri, string $body, string $contentType): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => $contentType], $body);
    }

    public function testTheConfigurationFileCanBePublished(): void
    {
        $files = ServiceProvider::pathsToPublish(DaprServiceProvider::class, 'dapr-config');

        self::assertSame([config_path('dapr.php')], array_values($files));
        self::assertFileExists((string) array_key_first($files));
    }

    public function testTheProxyCommandGeneratesTheListedProxiesOrWarnsThatItCannot(): void
    {
        $directory = sys_get_temp_dir() . '/dapr-command-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $this->app['config']->set('dapr.actor_proxies', [\Dapr\Tests\Fixtures\Laravel\CounterApi::class]);
        $this->app['config']->set('dapr.actor_proxy_cache_dir', $directory);
        try {
            chmod($directory, 0o777);
            $this->artisan('dapr:proxies')->expectsOutputToContain('No proxies generated')->assertSuccessful()->run();
            self::assertSame([], glob($directory . '/*') ?: []);

            chmod($directory, 0o755);
            $this->artisan('dapr:proxies')->expectsOutputToContain('Generated ')->assertSuccessful()->run();
            self::assertCount(1, glob($directory . '/*.php') ?: []);
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }
}
