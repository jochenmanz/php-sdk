<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Tests\Mocks\WebServer;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

class FrameworklessHostTest extends TestCase
{
    public function testTheExampleForPlainPhpServesCallbacksAndItsOwnRoutes(): void
    {
        $server = WebServer::start(dirname(__DIR__, 2) . '/examples/frameworkless/index.php');
        $http = new Client(['base_uri' => $server->url, 'http_errors' => false, 'timeout' => 10]);
        try {
            $config = $http->get('/dapr/config');
            $delivery = $http->post('/dapr/pubsub/pubsub/orders', ['body' => json_encode([
                'specversion' => '1.0',
                'id' => 'evt-1',
                'source' => 'checkout',
                'type' => 'com.dapr.event.sent',
                'data' => ['orderId' => 7],
            ], JSON_THROW_ON_ERROR)]);
            $own = $http->get('/');
            $unknown = $http->get('/nothing/here');
        } finally {
            $log = $server->stop();
        }

        self::assertSame(200, $config->getStatusCode(), $log);
        self::assertSame(['entities' => ['Counter']], self::json($config));
        self::assertSame(['status' => 'SUCCESS'], self::json($delivery));
        self::assertSame(['status' => 'ok'], self::json($own));
        self::assertSame(404, $unknown->getStatusCode());
        self::assertStringStartsWith('application/json', $unknown->getHeaderLine('Content-Type'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
