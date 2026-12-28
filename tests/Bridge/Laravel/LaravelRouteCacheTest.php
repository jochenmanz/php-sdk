<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class LaravelRouteCacheTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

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

    public function testCachedRoutesServeDapr(): void
    {
        $this->php(['artisan', 'route:cache']);
        $answer = json_decode($this->php(['serve.php'], json_encode(self::requests())), true, flags: JSON_THROW_ON_ERROR);

        self::assertTrue($answer['routesAreCached']);
        $responses = $answer['responses'];
        self::assertSame(['status' => 200, 'body' => '{"status":"SUCCESS"}'], $responses['topic']);
        self::assertSame(['status' => 200, 'body' => '"x\/y"'], $responses['actor']);
        self::assertSame(200, $responses['job']['status']);
        self::assertSame("a/b\n", file_get_contents(self::$log));
        self::assertSame(['status' => 200, 'body' => ''], $responses['healthz']);
        self::assertSame(['Foo'], json_decode($responses['config']['body'], true)['entities']);
        self::assertSame('app page about', $responses['page']['body']);
        self::assertSame(419, $responses['form']['status'], 'Only the routes of Dapr need no CSRF token');
    }

    /**
     * Laravel does not read the `.env` file once the configuration is cached. The real environment wins, because the cache
     * may be older.
     */
    public function testTheEnvFileStaysInForceWhenTheConfigurationIsCached(): void
    {
        $env = self::$app . '/.env';
        file_put_contents($env, "APP_API_TOKEN=from-file\nDAPR_HTTP_ENDPOINT=http://from-file:1\n");
        $requests = json_encode([
            'none' => ['method' => 'GET', 'uri' => '/dapr/config'],
            'file' => ['method' => 'GET', 'uri' => '/dapr/config', 'token' => 'from-file'],
            'environment' => ['method' => 'GET', 'uri' => '/dapr/config', 'token' => 'from-environment'],
        ]);
        $statuses = fn(array $environment = []): array => array_column(
            json_decode($this->php(['serve.php'], $requests, $environment), true, flags: JSON_THROW_ON_ERROR)['responses'],
            'status',
        );
        try {
            self::assertSame([401, 200, 401], $statuses());
            $this->php(['artisan', 'config:cache']);
            self::assertSame([401, 200, 401], $statuses());
            self::assertSame([401, 401, 200], $statuses(['APP_API_TOKEN' => 'from-environment']));

            $endpoint = fn(array $environment = []): string => json_decode($this->php(['serve.php'], '[]', $environment), true)['sidecar'];
            self::assertSame('http://from-file:1', $endpoint());
            self::assertSame('http://localhost:4321', $endpoint(['DAPR_HTTP_PORT' => '4321']));
        } finally {
            $this->php(['artisan', 'config:clear']);
            unlink($env);
        }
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
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    private function php(array $arguments, ?string $input = null, array $environment = []): string
    {
        $process = new Process([PHP_BINARY, ...$arguments], self::$app, [...self::environment(), ...$environment], $input);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());

        return $process->getOutput();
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
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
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
            'bootstrap/providers.php' => <<<'PHP'
                <?php
                return [Dapr\Bridge\Laravel\DaprServiceProvider::class];
                PHP,
            'config/dapr.php' => <<<'PHP'
                <?php
                return [
                    'actors' => [['class' => Dapr\Tests\Fixtures\Laravel\Counter::class, 'type' => 'Foo']],
                    'subscriptions' => [
                        ['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler::class],
                    ],
                    'bindings' => [['name' => 'cron', 'handler' => Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler::class]],
                    'jobs' => [['name' => '*', 'handler' => Dapr\Tests\Fixtures\Laravel\FileLoggingJobHandler::class]],
                ];
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                Illuminate\Support\Facades\Route::post('/app/form', Dapr\Tests\Fixtures\Laravel\AppFormController::class);
                Illuminate\Support\Facades\Route::get('/{page}', Dapr\Tests\Fixtures\Laravel\AppPageController::class);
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
                    if (isset($spec['token'])) {
                        $request->headers->set('dapr-api-token', $spec['token']);
                    }
                    $response = $kernel->handle($request);
                    $responses[$name] = ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent()];
                }
                $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
                echo json_encode(['sidecar' => Dapr\Client\SidecarConfig::fromEnvironment()->httpEndpoint, 'routesAreCached' => $app->routesAreCached(), 'responses' => $responses]);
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
