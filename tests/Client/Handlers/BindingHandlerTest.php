<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\BindingRequest;
use Dapr\Client\BindingResponse;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class BindingHandlerTest extends DaprTests
{
    public function testInvokeBindingSendsRequest(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, ['X-Custom' => 'value'], json_encode(['result' => 'ok'])),
        ]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $request = new BindingRequest('my-binding', 'create', '{"data":"hello"}', ['key' => 'val']);
        $response = $handler->send($request);

        $this->assertInstanceOf(BindingResponse::class, $response);
        $this->assertSame($request, $response->request);
        $this->assertSame(['result' => 'ok'], $response->data);
        $this->assertArrayHasKey('X-Custom', $response->metadata);

        $httpRequest = $stack->history[0]['request'];
        $this->assertRequestMethod('PUT', $httpRequest);
        $this->assertRequestUri('/v1.0/bindings/my-binding', $httpRequest);
        $this->assertRequestBody(
            json_encode(['data' => '{"data":"hello"}', 'metadata' => ['key' => 'val'], 'operation' => 'create']),
            $httpRequest,
        );
    }

    public function testInvokeBindingWithMinimalRequest(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, [], json_encode([])),
        ]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $request = new BindingRequest('simple-binding', 'read');
        $response = $handler->send($request);

        $this->assertSame([], $response->data);

        $httpRequest = $stack->history[0]['request'];
        $this->assertRequestMethod('PUT', $httpRequest);
        $this->assertRequestUri('/v1.0/bindings/simple-binding', $httpRequest);
        $body = json_decode((string) $httpRequest->getBody(), true, flags: JSON_THROW_ON_ERROR);
        ksort($body);
        self::assertSame(['data' => null, 'metadata' => [], 'operation' => 'read'], $body);
    }

    public function testInvokeBindingSendsEmptyMetadataAsAnObjectAndReadsA204AsNoData(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $response = $handler->send(new BindingRequest('mail', 'create', 'hello'));

        $this->assertNull($response->data, 'Empty binding response should yield null data');
        $this->assertSame(
            '{"data":"hello","metadata":{},"operation":"create"}',
            (string) $stack->history[0]['request']->getBody(),
        );
    }

    public function testABindingThatAnswersTextReturnsItAsIs(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, ['Content-Type' => 'text/plain'], 'file contents')]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        self::assertSame('file contents', $handler->send(new BindingRequest('files', 'get'))->data);
    }

    public function testABindingTextAnswerLabelledAsJsonIsReturnedAsIs(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, ['Content-Type' => 'application/json'], 'plain text')]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        self::assertSame('plain text', $handler->send(new BindingRequest('files', 'get'))->data);
    }

    public function testAnAnswerThatIsNoJsonStaysTextAlsoWhenItLooksLikeANumber(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, ['Content-Type' => 'text/plain'], '42'),
            new Response(200, ['Content-Type' => 'Application/JSON'], '42'),
        ]);
        $handler = new \Dapr\Client\Handlers\BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));
        $read = static fn(): mixed => $handler->send(new \Dapr\Client\BindingRequest('b', 'get'))->data;

        $this->assertSame('42', $read());
        $this->assertSame(42, $read());
    }

    public function testATextAnswerIsNoArray(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, ['Content-Type' => 'text/plain'], 'file contents')]);
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->expectException(\InvalidArgumentException::class);
        $handler->send(new BindingRequest('files', 'get'), as: 'array');
    }
}
