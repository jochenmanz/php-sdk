<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class InvokeHandlerTest extends DaprTests
{
    public function testInvokeMethodGet(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], json_encode('ok'))]);
        $handler = new InvokeHandler($stack->client);
        $response = $handler->invokeMethod('my-app', 'status', httpMethod: 'GET');

        $this->assertSame(200, $response->getStatusCode());

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/invoke/my-app/method/status', $request);
        $this->assertRequestBody('', $request);
    }

    public function testInvokeMethodPostWithData(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], json_encode(['received' => true]))]);
        $handler = new InvokeHandler($stack->client);
        $response = $handler->invokeMethod('my-app.namespace', 'submit', ['item' => 'test']);

        $this->assertSame(200, $response->getStatusCode());

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/invoke/my-app.namespace/method/submit', $request);
        $this->assertRequestBody(json_encode(['item' => 'test']), $request);
    }

    public function testInvokeMethodWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = new InvokeHandler($stack->client);
        $handler->invokeMethod('my-app', 'check', httpMethod: 'GET', headers: ['X-Trace' => 'abc']);

        $request = $stack->history[0]['request'];
        $this->assertSame('abc', $request->getHeaderLine('X-Trace'));
    }

    public function testInvokeMethodWithEncodedMethodName(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = new InvokeHandler($stack->client);
        $handler->invokeMethod('my-app', 'users/123', httpMethod: 'GET');

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/invoke/my-app/method/users/123', $request);
    }

    public function testInvocationPreservesJsonValues(): void
    {
        foreach ([false, '', null] as $value) {
            $stack = $this->getHttpClientStack([new Response(200)]);
            new InvokeHandler($stack->client)
                ->invokeMethod('app', 'method', $value);
            self::assertSame(
                $value === null ? '' : json_encode($value),
                (string) $stack->history[0]['request']->getBody(),
            );
        }
    }

    public function testQueryParametersAndRawBodiesReachTheCalledApp(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200)]);
        $handler = new InvokeHandler($stack->client);

        $handler->invokeMethod('files', 'upload', 'a,b;1,2', 'PUT', query: ['page' => '2'], contentType: 'text/csv');

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('page=2', $request);
        $this->assertRequestBody('a,b;1,2', $request);
        self::assertSame('text/csv', $request->getHeaderLine('Content-Type'));
    }

    public function testContentTypeHeaderControlsStringEncodingUnlessExplicitlyOverridden(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(200)]);
        $handler = new InvokeHandler($stack->client);
        $headers = ['CONTENT-TYPE' => ['text/csv']];

        $handler->invokeMethod('files', 'upload', 'one,two', 'PUT', $headers);
        $handler->invokeMethod('files', 'upload', 'one,two', 'PUT', $headers, contentType: 'Application/JSON');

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
        $handler = new InvokeHandler($stack->client);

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
        new InvokeHandler($stack->client)->invoke('orders', 'create');
    }

    public function testATextResponseIsNoObject(): void
    {
        $text = new Response(200, ['Content-Type' => 'text/html'], '<h1>Sign in</h1>');
        $stack = $this->getHttpClientStack([$text, $text]);
        $handler = new InvokeHandler($stack->client);

        self::assertSame('<h1>Sign in</h1>', $handler->invoke('orders', 'get', as: 'string'));
        $this->expectException(\InvalidArgumentException::class);
        $handler->invoke('orders', 'get', as: \Dapr\Actors\ActorReference::class);
    }

    public function testInvokeReturnsTheDecodedBody(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200, body: '{"id":7}')]);
        $body = new InvokeHandler($stack->client)
            ->invoke('orders', 'create', ['item' => 'x']);

        self::assertSame(['id' => 7], $body);
    }
}
