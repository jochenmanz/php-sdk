<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

class FrameworklessHostTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $serverLog = '';

    private static Client $http;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        $missing = array_filter(
            ['proc_open', 'stream_socket_server', 'fsockopen'],
            static fn(string $function): bool => !function_exists($function),
        );
        if ($missing !== []) {
            self::markTestSkipped('Disabled: ' . implode(', ', $missing) . '; the built-in web server cannot be started');
        }

        // @mago-expect lint:no-error-control-operator — a failure is the signal to skip, not a warning to report
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            self::markTestSkipped("Cannot bind a local port: {$errorMessage}");
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        self::$serverLog = (string) tempnam(sys_get_temp_dir(), 'frameworkless-host-');
        // @mago-expect lint:no-error-control-operator — a failure is the signal to skip, not a warning to report
        $server = @proc_open(
            // The shell opens the log, because Infection replaces the file streams that ['file', ...] needs
            ['sh', '-c', 'exec "$@" >"$0" 2>&1', self::$serverLog, PHP_BINARY, '-S', "127.0.0.1:{$port}", 'examples/frameworkless/index.php'],
            [['null'], ['null'], ['null']],
            $pipes,
            dirname(__DIR__, 2),
        );
        if (!is_resource($server)) {
            self::stopServer();
            self::markTestSkipped('Cannot start the PHP built-in web server');
        }
        self::$server = $server;

        for ($attempt = 0; $attempt < 50; $attempt++) {
            if (!proc_get_status($server)['running']) {
                break;
            }
            // @mago-expect lint:no-error-control-operator — the server is still starting, so refusals are expected
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
            if ($connection !== false) {
                fclose($connection);
                self::$http = new Client([
                    'base_uri' => "http://127.0.0.1:{$port}",
                    'http_errors' => false,
                    'timeout' => 10,
                ]);

                return;
            }
            usleep(100_000);
        }

        $log = (string) file_get_contents(self::$serverLog);
        self::stopServer();
        self::markTestSkipped("The PHP built-in web server did not come up: {$log}");
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::stopServer();
    }

    public function testTheExampleForPlainPhpServesCallbacksAndItsOwnRoutes(): void
    {
        $config = self::$http->get('/dapr/config');
        self::assertSame(200, $config->getStatusCode());
        self::assertSame(['entities' => ['Counter']], self::json($config));

        $delivery = self::$http->post('/dapr/pubsub/pubsub/orders', ['body' => json_encode([
            'specversion' => '1.0',
            'id' => 'evt-1',
            'source' => 'checkout',
            'type' => 'com.dapr.event.sent',
            'data' => ['orderId' => 7],
        ], JSON_THROW_ON_ERROR)]);
        self::assertSame(['status' => 'SUCCESS'], self::json($delivery));

        self::assertSame(['status' => 'ok'], self::json(self::$http->get('/')));
        $unknown = self::$http->get('/nothing/here');
        self::assertSame(404, $unknown->getStatusCode());
        self::assertStringStartsWith('application/json', $unknown->getHeaderLine('Content-Type'));
    }

    private static function stopServer(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$serverLog !== '') {
            // @mago-expect lint:no-error-control-operator — cleanup of a temp file that may already be gone
            @unlink(self::$serverLog);
            self::$serverLog = '';
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
