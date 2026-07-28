<?php

use Dapr\Client\Handlers\PromiseHandler;
use Dapr\exceptions\DaprException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

class PromiseHandlerTest extends TestCase
{
    private PromiseHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = new PromiseHandler();
    }

    public function testDefaultTransformResultPassesResponseThrough(): void
    {
        $response = new Response(200, [], '{"ok": true}');
        $promise = $this->handler->handle(new FulfilledPromise($response));
        $this->assertSame($response, $promise->wait(true));
    }

    public function testDefaultTransformResultThrowsDaprException(): void
    {
        $daprException = new DaprException('test error', 500);
        $promise = $this->handler->handle(new RejectedPromise($daprException));
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('test error');
        $promise->wait(true);
    }

    public function testDefaultErrorTransformerConvertsServerException(): void
    {
        $request = new Request('GET', '/test');
        $response = new Response(500, [], '{"error":"Internal Server Error"}');
        $exception = new ServerException('Server Error', $request, $response);
        $promise = $this->handler->handle(new RejectedPromise($exception));
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('{"error":"Internal Server Error"}');
        $promise->wait(true);
    }

    public function testDefaultErrorTransformerConvertsClientException(): void
    {
        $request = new Request('GET', '/test');
        $response = new Response(400, [], '{"error":"Bad Request"}');
        $exception = new ClientException('Bad Request', $request, $response);
        $promise = $this->handler->handle(new RejectedPromise($exception));
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('{"error":"Bad Request"}');
        $promise->wait(true);
    }

    public function testDefaultErrorTransformerReThrowsGenericException(): void
    {
        $exception = new \RuntimeException('generic error');
        $promise = $this->handler->handle(new RejectedPromise($exception));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('generic error');
        $promise->wait(true);
    }

    public function testCustomTransformResultIsUsed(): void
    {
        $response = new Response(200, [], '{"ok": true}');
        $promise = $this->handler->handle(
            new FulfilledPromise($response),
            fn(ResponseInterface $r): int => $r->getStatusCode(),
        );
        $this->assertSame(200, $promise->wait(true));
    }

    public function testCustomErrorTransformerIsUsed(): void
    {
        $exception = new \RuntimeException('custom');
        $promise = $this->handler->handle(
            new RejectedPromise($exception),
            errorTransformer: fn(\Throwable $e): string => 'handled: ' . $e->getMessage(),
        );
        $this->assertSame('handled: custom', $promise->wait(true));
    }
}
