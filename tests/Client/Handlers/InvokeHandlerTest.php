<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class InvokeHandlerTest extends TestCase
{
    /** @return iterable<string, array{0: mixed, 1: string, 2: string, 3?: array<string, mixed>, 4?: ?string}> */
    public static function bodies(): iterable
    {
        $json = 'application/json';
        yield 'nothing' => [null, '', $json];
        yield 'false' => [false, 'false', $json];
        yield 'empty text' => ['', '""', $json];
        yield 'text of another type' => ['a,b;1,2', 'a,b;1,2', 'text/csv', [], 'text/csv'];
        yield 'type in the headers' => ['a,b', 'a,b', 'text/csv', ['CONTENT-TYPE' => ['text/csv']]];
        yield 'type beside another in the headers' => ['a,b', '"a,b"', 'Application/JSON', ['CONTENT-TYPE' => ['text/csv']], 'Application/JSON'];
    }

    /** @param array<string, mixed> $headers */
    #[DataProvider('bodies')]
    public function testTheContentTypeDecidesWhetherTextIsEncoded(mixed $data, string $body, string $sentType, array $headers = [], ?string $type = null): void
    {
        $transport = new MockTransport([new Response(200)]);
        DaprClient::over($transport)->invoke->invokeMethod('files', 'upload', $data, 'PUT', $headers, contentType: $type);

        $request = $transport->lastRequest();
        self::assertSame([$body, [$sentType]], [(string) $request?->getBody(), $request?->getHeader('Content-Type')]);
    }

    #[TestWith([null])]
    #[TestWith(['text/csv'])]
    public function testEveryHeaderReachesTheApp(?string $type): void
    {
        $transport = new MockTransport([new Response(200)]);
        DaprClient::over($transport)->invoke->invokeMethod('files', 'upload', 'a', headers: ['X-Tenant' => 'acme', 'X-Region' => 'west'], contentType: $type);

        self::assertSame(['acme', 'west'], [$transport->lastRequest()?->getHeaderLine('X-Tenant'), $transport->lastRequest()?->getHeaderLine('X-Region')]);
    }

    public function testAnAnswerIsDecodedOnlyWhenItIsJson(): void
    {
        self::assertSame(['id' => 7], DaprClient::over(new MockTransport([new Response(200, ['Content-Type' => 'Application/JSON'], '{"id":7}')]))->invoke->invoke('orders', 'get'));
        $page = new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<h1>Sign in</h1>');
        $invoke = DaprClient::over(new MockTransport([new Response(200, [], '{"id":7}'), $page, new Response(204), $page]))->invoke;

        self::assertSame(['id' => 7], $invoke->invoke('orders', 'get'));
        self::assertSame('<h1>Sign in</h1>', $invoke->invoke('orders', 'get'));
        self::assertNull($invoke->invoke('orders', 'get'));
        $this->expectException(InvalidArgumentException::class);
        $invoke->invoke('orders', 'get', as: ActorReference::class);
    }
}
