<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class InvokeHandlerTest extends DaprTests
{
    public function testInvokeMethodGet(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], json_encode('ok'))]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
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
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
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
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $appId = new AppId('my-app');
        $handler->invokeMethod('GET', $appId, 'check', headers: ['X-Trace' => 'abc']);

        $request = $stack->history[0]['request'];
        $this->assertSame('abc', $request->getHeaderLine('X-Trace'));
    }

    public function testInvokeMethodWithEncodedMethodName(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $appId = new AppId('my-app');
        $handler->invokeMethod('GET', $appId, 'users/123');

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/invoke/my-app/method/users/123', $request);
    }

    public function testInvocationPreservesJsonValues(): void
    {
        foreach ([false, '', null] as $value) {
            $stack = $this->getHttpClientStack([new Response(200)]);
            new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client))
                ->invokeMethod('POST', new AppId('app'), 'method', $value);
            self::assertSame(
                $value === null ? '' : json_encode($value),
                (string) $stack->history[0]['request']->getBody(),
            );
        }
    }

    public function testQueryParametersAndRawBodiesReachTheCalledApp(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200)]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $handler->invokeMethod('PUT', new AppId('files'), 'upload', 'a,b;1,2', query: ['page' => '2'], contentType: 'text/csv');

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('page=2', $request);
        $this->assertRequestBody('a,b;1,2', $request);
        self::assertSame('text/csv', $request->getHeaderLine('Content-Type'));
    }

    public function testContentTypeHeaderControlsStringEncodingUnlessExplicitlyOverridden(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(200)]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $app = new AppId('files');
        $headers = ['CONTENT-TYPE' => ['text/csv']];

        $handler->invokeMethod('PUT', $app, 'upload', 'one,two', $headers);
        $handler->invokeMethod('PUT', $app, 'upload', 'one,two', $headers, contentType: 'Application/JSON');

        self::assertSame('one,two', (string) $stack->history[0]['request']->getBody());
        self::assertSame('"one,two"', (string) $stack->history[1]['request']->getBody());
        self::assertSame(['Application/JSON'], $stack->history[1]['request']->getHeader('Content-Type'));
    }

    public function testCallDecodesTheResponseBody(): void
    {
        $stack = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(200, body: '{"id":7}'),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'plain text'),
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        self::assertSame(['id' => 7], $handler->invoke('orders', 'create', ['item' => 'x']));
        self::assertSame('plain text', $handler->invoke('orders', 'ping', httpMethod: 'GET'));
        self::assertNull($handler->invoke('orders', 'noop'));
        $this->assertRequestUri('/v1.0/invoke/orders/method/create', $stack->history[0]['request']);
        $this->assertRequestBody('{"item":"x"}', $stack->history[0]['request']);
    }

    public function testCallRefusesAMalformedJsonBody(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], '{oops')]);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client))->invoke('orders', 'create');
    }

    public function testATextResponseIsNoObject(): void
    {
        $text = new Response(200, ['Content-Type' => 'text/html'], '<h1>Sign in</h1>');
        $stack = $this->getHttpClientStack([$text, $text]);
        $handler = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        self::assertSame('<h1>Sign in</h1>', $handler->invoke('orders', 'get', as: 'string'));
        $this->expectException(\InvalidArgumentException::class);
        $handler->invoke('orders', 'get', as: AppId::class);
    }

    public function testInvokeReturnsTheDecodedBody(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200, body: '{"id":7}')]);
        $body = new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client))
            ->invoke('orders', 'create', ['item' => 'x']);

        self::assertSame(['id' => 7], $body);
    }
}
