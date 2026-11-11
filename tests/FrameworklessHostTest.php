<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Runs `examples/frameworkless/index.php` under PHP's built-in web server and calls it the way a sidecar would. None
 * of these endpoints call out, so no sidecar is needed. Skips when the sandbox cannot start a server or bind a port.
 */
// @mago-expect lint:too-many-methods — one test per sidecar callback the host answers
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
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", 'examples/frameworkless/index.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', self::$serverLog, 'w'], 2 => ['file', self::$serverLog, 'w']],
            $pipes,
            dirname(__DIR__),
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

    public function testActorConfigNamesTheActorType(): void
    {
        $response = self::$http->get('/dapr/config');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['entities' => ['Counter']], self::json($response));
    }

    public function testDiscoveryListsTheTopicAndTheBulkSubscription(): void
    {
        $response = self::$http->get('/dapr/subscribe');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            ['pubsubname' => 'pubsub', 'topic' => 'orders', 'route' => '/dapr/pubsub/pubsub/orders'],
            [
                'pubsubname' => 'pubsub',
                'topic' => 'orders-bulk',
                'route' => '/dapr/pubsub/pubsub/orders-bulk',
                'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 10, 'maxAwaitDurationMs' => 500],
            ],
        ], self::json($response));
    }

    public function testHealthAnswers200(): void
    {
        self::assertSame(200, self::$http->get('/healthz')->getStatusCode());
    }

    public function testBindingProbeAnswers200(): void
    {
        self::assertSame(200, self::$http->request('OPTIONS', '/cron')->getStatusCode());
    }

    public function testCloudEventDeliveryAnswersSuccess(): void
    {
        $response = self::$http->post('/dapr/pubsub/pubsub/orders', [
            'headers' => ['Content-Type' => 'application/cloudevents+json'],
            'body' => json_encode([
                'specversion' => '1.0',
                'id' => 'evt-1',
                'source' => 'checkout',
                'type' => 'com.dapr.event.sent',
                'datacontenttype' => 'application/json',
                'data' => ['orderId' => 7],
                'topic' => 'orders',
                'pubsubname' => 'pubsub',
                'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            ], JSON_THROW_ON_ERROR),
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'SUCCESS'], self::json($response));
    }

    public function testBulkDeliveryReportsEveryEntry(): void
    {
        $event = static fn(string $id): array => [
            'specversion' => '1.0',
            'id' => $id,
            'source' => 'checkout',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'application/json',
            'data' => ['orderId' => $id],
        ];
        $response = self::$http->post('/dapr/pubsub/pubsub/orders-bulk', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode([
                'id' => 'bulk-1',
                'topic' => 'orders-bulk',
                'pubsubname' => 'pubsub',
                'entries' => [
                    ['entryId' => 'a', 'event' => $event('evt-a'), 'contentType' => 'application/cloudevents+json'],
                    ['entryId' => 'b', 'event' => $event('evt-b'), 'contentType' => 'application/cloudevents+json'],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'statuses' => [['entryId' => 'a', 'status' => 'SUCCESS'], ['entryId' => 'b', 'status' => 'SUCCESS']],
        ], self::json($response));
    }

    public function testJobTriggerAnswers200(): void
    {
        $response = self::$http->post('/job/nightly-report', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"report":"sales"}',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testFallbackServesTheHostsOwnRoute(): void
    {
        $response = self::$http->get('/');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], self::json($response));
    }

    public function testUnknownPathAnswers404Json(): void
    {
        $response = self::$http->get('/nothing/here');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertArrayHasKey('errorCode', self::json($response));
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
