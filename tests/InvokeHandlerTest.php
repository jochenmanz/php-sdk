<?php

use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;
use GuzzleHttp\Psr7\Response;
use Dapr\Client\Handlers\PromiseHandler;

require_once __DIR__ . '/DaprTests.php';

class InvokeHandlerTest extends DaprTests
{
    public function testInvokeMethodGet(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], json_encode('ok'))]);
        $handler = new InvokeHandler($stack->client, new \Dapr\Client\Handlers\PromiseHandler());
        $appId = new AppId('my-app');
        $response = $handler->invokeMethod('GET', $appId, 'status');

        $this->assertSame(200, $response->getStatusCode());

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/invoke/my-app/method/status', $request);
        $this->assertRequestBody('', $request);
    }

    public function testInvokeMethodPostWithData(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], json_encode(['received' => true]))]);
        $handler = new InvokeHandler($stack->client, new \Dapr\Client\Handlers\PromiseHandler());
        $appId = new AppId('my-app', 'namespace');
        $response = $handler->invokeMethod('POST', $appId, 'submit', ['item' => 'test']);

        $this->assertSame(200, $response->getStatusCode());

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/invoke/my-app.namespace/method/submit', $request);
        $this->assertRequestBody(json_encode(['item' => 'test']), $request);
    }

    public function testInvokeMethodWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = new InvokeHandler($stack->client, new \Dapr\Client\Handlers\PromiseHandler());
        $appId = new AppId('my-app');
        $handler->invokeMethod('GET', $appId, 'check', metadata: ['X-Trace' => 'abc']);

        $request = $stack->history[0]['request'];
        $this->assertSame('abc', $request->getHeaderLine('X-Trace'));
    }

    public function testInvokeMethodWithEncodedMethodName(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = new InvokeHandler($stack->client, new \Dapr\Client\Handlers\PromiseHandler());
        $appId = new AppId('my-app');
        $handler->invokeMethod('GET', $appId, 'users/123');

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/invoke/my-app/method/users/123', $request);
    }

    public function testInvocationPreservesJsonValues(): void
    {
        foreach ([false, '', null] as $value) {
            $stack = $this->getHttpClientStack([new Response(200)]);
            new InvokeHandler($stack->client, new PromiseHandler())
                ->invokeMethodAsync('POST', new AppId('app'), 'method', $value)
                ->wait();
            self::assertSame(
                $value === null ? '' : json_encode($value),
                (string) $stack->history[0]['request']->getBody(),
            );
        }
    }
}
