<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * `php artisan route:cache` on a real Laravel application: a directory with `bootstrap/app.php`,
 * `bootstrap/providers.php`, `config/dapr.php` and `routes/web.php`, as an app has them. The cache is written by the
 * real command, then a fresh process boots the app and sends requests through its HTTP kernel, with the cached routes.
 * Each process is a fresh application, as `route:cache` itself builds one.
 */
class LaravelRouteCacheTest extends TestCase
{
    private const string EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

    private static string $app;

    private static string $log;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$app = sys_get_temp_dir() . '/dapr-laravel-app-' . getmypid();
        self::$log = self::$app . '/storage/logs/jobs.log';
        self::writeApplication(self::$app);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::$app);
    }

    public function testCachedRoutesAnswerLikeTheRegisteredOnes(): void
    {
        $cacheFile = self::$app . '/bootstrap/cache/routes-v7.php';
        self::assertFileDoesNotExist($cacheFile);

        $registered = $this->send(self::requests());
        $this->artisan('route:cache');
        // Both only read the cache the command wrote, so they run side by side.
        $list = $this->start([PHP_BINARY, 'artisan', 'route:list', '--name=dapr', '--json']);
        $send = $this->start([PHP_BINARY, 'serve.php'], json_encode(self::requests()));
        // The readme points at this command to find the routes.
        $listed = json_decode($this->finish($list), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('dapr.callback.0', array_column($listed, 'name'));
        $cached = json_decode($this->finish($send), true, flags: JSON_THROW_ON_ERROR);

        self::assertFileExists($cacheFile);
        self::assertStringContainsString('DaprCallbackController', (string) file_get_contents($cacheFile));
        self::assertFalse($registered['routesAreCached']);
        self::assertTrue($cached['routesAreCached']);
        self::assertSame($registered['responses'], $cached['responses']);

        $responses = $cached['responses'];
        self::assertSame(['status' => 200, 'body' => '{"status":"SUCCESS"}'], $responses['topic']);
        self::assertSame(['status' => 200, 'body' => '"x\/y"'], $responses['actor']);
        self::assertSame(200, $responses['job']['status']);
        self::assertSame(200, $responses['healthz']['status']);
        self::assertSame('', $responses['healthz']['body']);
        self::assertSame(['Foo'], json_decode($responses['config']['body'], true)['entities']);
        self::assertSame('app page about', $responses['page']['body']);
        self::assertSame(419, $responses['form']['status']);
        // The handler ran once per process, with the decoded job name.
        self::assertSame("a/b\na/b\n", file_get_contents(self::$log));

        $this->artisan('route:clear');
        self::assertFileDoesNotExist($cacheFile);

        // The readme tells the app to publish the config with this tag.
        $this->artisan('vendor:publish', '--tag=dapr-config', '--force');
        self::assertStringContainsString("'reentrancy'", (string) file_get_contents(self::$app . '/config/dapr.php'));
    }

    /**
     * @return array<string, array{method: string, uri: string, body?: string, contentType?: string}>
     */
    private static function requests(): array
    {
        return [
            'config' => ['method' => 'GET', 'uri' => '/dapr/config'],
            'healthz' => ['method' => 'GET', 'uri' => '/healthz'],
            'topic' => [
                'method' => 'POST',
                'uri' => '/dapr/pubsub/bus/orders',
                'body' => self::EVENT,
                'contentType' => 'application/cloudevents+json',
            ],
            'job' => [
                'method' => 'POST',
                'uri' => '/job/a%2Fb',
                'body' => '{"data":"n"}',
                'contentType' => 'application/json',
            ],
            'actor' => [
                'method' => 'PUT',
                'uri' => '/actors/Foo/x%2Fy/method/run',
                'body' => '{}',
                'contentType' => 'application/json',
            ],
            'form' => ['method' => 'POST', 'uri' => '/app/form'],
            'page' => ['method' => 'GET', 'uri' => '/about'],
        ];
    }

    /**
     * Boots the application in a new process and sends the requests through its HTTP kernel.
     *
     * @param array<string, array{method: string, uri: string, body?: string, contentType?: string}> $requests
     *
     * @return array{routesAreCached: bool, responses: array<string, array{status: int, body: string}>}
     */
    private function send(array $requests): array
    {
        return json_decode(
            $this->finish($this->start([PHP_BINARY, 'serve.php'], json_encode($requests))),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param list<string> $command
     */
    private function start(array $command, ?string $input = null): Process
    {
        $process = new Process($command, self::$app, self::environment(), $input);
        $process->start();

        return $process;
    }

    /**
     * @return string the process's output
     */
    private function finish(Process $process): string
    {
        $process->wait();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());

        return $process->getOutput();
    }

    /**
     * @param string ...$arguments the command and its options
     *
     * @return string the command's output
     */
    private function artisan(string ...$arguments): string
    {
        return $this->finish($this->start([PHP_BINARY, 'artisan', ...$arguments]));
    }

    /**
     * Laravel's CSRF middleware steps aside under `testing`, so the app runs as `local`.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        return [
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            'DAPR_TEST_LOG' => self::$log,
        ];
    }

    private static function writeApplication(string $app): void
    {
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        $files = [
            'bootstrap/app.php' => <<<PHP
                <?php
                require_once {$autoload};

                return Illuminate\\Foundation\\Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(web: __DIR__ . '/../routes/web.php')
                    ->withMiddleware(static function (Illuminate\\Foundation\\Configuration\\Middleware \$middleware): void {})
                    ->withExceptions(static function (Illuminate\\Foundation\\Configuration\\Exceptions \$exceptions): void {})
                    ->create();
                PHP,
            // Where an app lists its providers since Laravel 11.
            'bootstrap/providers.php' => <<<'PHP'
                <?php
                return [Dapr\Bridge\Laravel\DaprServiceProvider::class];
                PHP,
            'config/dapr.php' => <<<'PHP'
                <?php
                return [
                    'actors' => [['class' => Fixtures\Laravel\Counter::class, 'type' => 'Foo']],
                    'subscriptions' => [
                        ['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => Fixtures\Laravel\RecordingTopicHandler::class],
                    ],
                    'bindings' => [['name' => 'cron', 'handler' => Fixtures\Laravel\RecordingBindingHandler::class]],
                    'jobs' => [['name' => '*', 'handler' => Fixtures\Laravel\FileLoggingJobHandler::class]],
                ];
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                Illuminate\Support\Facades\Route::post('/app/form', Fixtures\Laravel\AppFormController::class);
                Illuminate\Support\Facades\Route::get('/{page}', Fixtures\Laravel\AppPageController::class);
                PHP,
            'artisan' => <<<'PHP'
                <?php
                $app = require __DIR__ . '/bootstrap/app.php';
                exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput()));
                PHP,
            'serve.php' => <<<'PHP'
                <?php
                $app = require __DIR__ . '/bootstrap/app.php';
                $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
                $responses = [];
                foreach (json_decode(stream_get_contents(STDIN), true) as $name => $spec) {
                    $request = Illuminate\Http\Request::create($spec['uri'], $spec['method'], content: $spec['body'] ?? '');
                    if (isset($spec['contentType'])) {
                        $request->headers->set('Content-Type', $spec['contentType']);
                    }
                    $response = $kernel->handle($request);
                    $responses[$name] = ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent()];
                }
                echo json_encode(['routesAreCached' => $app->routesAreCached(), 'responses' => $responses]);
                PHP,
        ];

        $filesystem = new Filesystem();
        foreach ($files as $path => $contents) {
            $filesystem->dumpFile("{$app}/{$path}", $contents . "\n");
        }
        foreach ([
            'bootstrap/cache',
            'storage/framework/cache',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/logs',
        ] as $directory) {
            $filesystem->mkdir("{$app}/{$directory}");
        }
    }
}
