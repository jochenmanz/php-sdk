<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Tests\Fixtures\Laravel\AppFormController;
use Dapr\Tests\Fixtures\Laravel\AppPageController;
use Dapr\Tests\Fixtures\Laravel\Counter;
use Dapr\Tests\Fixtures\Laravel\RecordingAnyJobHandler;
use Dapr\Tests\Fixtures\Laravel\RecordingBindingHandler;
use Dapr\Tests\Fixtures\Laravel\RecordingJobHandler;
use Dapr\Tests\Fixtures\Laravel\RecordingTopicHandler;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Orchestra\Testbench\TestCase;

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

    public function testThePackageConfigIsMergedUnderTheAppsOwn(): void
    {
        self::assertTrue(config('dapr.routes.enabled'));
        self::assertSame([], config('dapr.routes.middleware'));
        self::assertNull(config('dapr.http_port'));
    }

    public function testTheCsrfMiddlewareIsActiveInThisApp(): void
    {
        $response = $this->call('POST', '/app/form');

        self::assertSame(419, $response->getStatusCode());
    }

    public function testASidecarPostWithoutATokenReachesTheHandlerWhileTheWebRouteIsRefused(): void
    {
        self::assertSame(419, $this->call('POST', '/app/form')->getStatusCode());

        $topic = $this->sidecarPost('/dapr/pubsub/bus/orders', self::EVENT, 'application/cloudevents+json');
        $job = $this->sidecarPost('/job/x', '{"data":"x"}', 'application/json');

        self::assertSame(200, $topic->getStatusCode());
        self::assertSame('{"status":"SUCCESS"}', $topic->getContent());
        self::assertSame(200, $job->getStatusCode());
        self::assertCount(1, $this->app->make(RecordingTopicHandler::class)->received);
        self::assertSame(
            ['x'],
            array_map(static fn($job) => $job->name, $this->app->make(RecordingAnyJobHandler::class)->received),
        );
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
            array_map(static fn($job) => $job->name, $this->app->make(RecordingAnyJobHandler::class)->received),
        );
    }

    public function testAWrongMethodOnADaprPathGetsLaravelsOwn405(): void
    {
        $response = $this->call('POST', '/dapr/config');

        self::assertSame(405, $response->getStatusCode());
        self::assertStringContainsString('GET', (string) $response->headers->get('Allow'));
    }

    public function testTheDaprRoutesAreNotInTheWebGroup(): void
    {
        $router = $this->app['router'];
        $daprRoutes = array_filter($router->getRoutes()->getRoutes(), static fn($route): bool => str_starts_with(
            (string) $route->getName(),
            'dapr.callback.',
        ));

        self::assertNotEmpty($daprRoutes);
        foreach ($daprRoutes as $route) {
            self::assertNotContains('web', $route->middleware());
            self::assertNotContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($route));
        }
    }

    private function sidecarPost(string $uri, string $body, string $contentType): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => $contentType], $body);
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
