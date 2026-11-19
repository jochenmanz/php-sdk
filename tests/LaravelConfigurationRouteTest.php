<?php

declare(strict_types=1);

use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Fixtures\Laravel\ConfigurationController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;

/**
 * The Laravel mount of `ConfigurationReceiver` that `docs/hosting.md` documents, in a real application built the way
 * an app's `bootstrap/app.php` builds it: the route is registered in the `then` callback of `withRouting()`, after the
 * app's `routes/web.php`, on the root path the sidecar calls. Requests go through the real HTTP kernel; the `web` group's
 * CSRF check is active, because the app runs as `local`.
 */
class LaravelConfigurationRouteTest extends TestCase
{
    private const string UPDATE = '{"id":"sub-1","items":{"team/flag?x=1":{"value":"on","version":"3"}}}';

    /** @var list<ConfigurationUpdate> */
    private array $updates = [];

    private string|false $appToken = false;

    #[\Override]
    protected function setUp(): void
    {
        $this->appToken = getenv('APP_API_TOKEN');
        putenv('APP_API_TOKEN');
        parent::setUp();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        putenv($this->appToken === false ? 'APP_API_TOKEN' : "APP_API_TOKEN={$this->appToken}");
    }

    #[\Override]
    protected function resolveApplication()
    {
        return new ApplicationBuilder(new Application($this->getApplicationBasePath()))
            ->withProviders()
            ->withRouting(
                web: __DIR__ . '/Fixtures/laravel-routes/web.php',
                then: static function (): void {
                    Route::post('/configuration/configstore/{key?}', ConfigurationController::class)->where('key', '.*');
                },
            )
            ->withMiddleware(static function (): void {})
            ->withCommands()
            ->create();
    }

    /**
     * @param Application $app
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [DaprServiceProvider::class];
    }

    /** @param Application $app */
    #[\Override]
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app->instance('env', 'local');
        $app->singleton(ConfigurationReceiver::class, fn(): ConfigurationReceiver => new ConfigurationReceiver(
            'configstore',
            function (ConfigurationUpdate $update): void {
                $this->updates[] = $update;
            },
        ));
    }

    public function testTheSidecarsRootCallbackReachesTheReceiverWhileTheWebGroupRefusesAPost(): void
    {
        self::assertSame(419, $this->call('POST', '/app/form')->getStatusCode());

        $response = $this->sidecarPost('/configuration/configstore/team/flag?x=1', self::UPDATE);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->updates);
        self::assertSame('sub-1', $this->updates[0]->subscriptionId);
        self::assertSame(['team/flag?x=1'], array_keys($this->updates[0]->items));
        self::assertSame('on', $this->updates[0]->items['team/flag?x=1']->value);
    }

    public function testTheRouteIsOutsideTheWebGroup(): void
    {
        $route = $this->app['router']->getRoutes()->match(
            Illuminate\Http\Request::create('/configuration/configstore/flag', 'POST'),
        );

        self::assertSame(ConfigurationController::class, $route->getControllerClass());
        self::assertNotContains(PreventRequestForgery::class, $this->app['router']->gatherRouteMiddleware($route));
    }

    public function testTheReceiversOwnAnswersComeBackThroughTheController(): void
    {
        $response = $this->sidecarPost('/configuration/configstore/flag', '{');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', json_decode((string) $response->getContent(), true)['errorCode']);
        self::assertSame([], $this->updates);
    }

    public function testTheAppTokenIsRequiredWhenSet(): void
    {
        putenv('APP_API_TOKEN=s3cret');

        $missing = $this->sidecarPost('/configuration/configstore/flag', self::UPDATE);
        $wrong = $this->sidecarPost('/configuration/configstore/flag', self::UPDATE, ['HTTP_DAPR_API_TOKEN' => 'nope']);
        $right = $this->sidecarPost('/configuration/configstore/flag', self::UPDATE, ['HTTP_DAPR_API_TOKEN' => 's3cret']);

        self::assertSame([401, 401, 200], [
            $missing->getStatusCode(),
            $wrong->getStatusCode(),
            $right->getStatusCode(),
        ]);
        self::assertCount(1, $this->updates, 'only the call with the token reaches the callback');
    }

    /**
     * A POST the way the sidecar sends it: a raw JSON body, neither a session nor a CSRF token.
     *
     * @param array<string, string> $server
     */
    private function sidecarPost(string $uri, string $body, array $server = []): Illuminate\Testing\TestResponse
    {
        return $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', ...$server], $body);
    }
}
