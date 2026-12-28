<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\HttpFoundation;

use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class HttpFoundationPsr7ConverterTest extends TestCase
{
    private const string TARGET = '/actors/a%3Ab/x%2Fy/method/do%20it?filter=a%2Bb&ids%5B%5D=1&ids%5B%5D=2';

    private HttpFoundationPsr7Converter $converter;

    #[\Override]
    protected function setUp(): void
    {
        $this->converter = new HttpFoundationPsr7Converter();
    }

    public function testARequestKeepsItsEncodedPathQueryHeadersAndRawBody(): void
    {
        $body = "{\"n\":1}\n\x00\xff raw";
        $request = Request::create(self::TARGET, 'PUT', content: $body);
        $request->headers->set('X-Multi', ['one', 'two']);
        $request->headers->set('Content-Type', 'application/json');

        $psr = $this->converter->toPsrRequest($request);

        self::assertSame('PUT', $psr->getMethod());
        self::assertSame('/actors/a%3Ab/x%2Fy/method/do%20it', $psr->getUri()->getPath());
        self::assertSame('filter=a%2Bb&ids%5B%5D=1&ids%5B%5D=2', $psr->getUri()->getQuery());
        self::assertSame(['filter' => 'a+b', 'ids' => ['1', '2']], $psr->getQueryParams());
        self::assertSame(['one', 'two'], $psr->getHeader('x-multi'));
        self::assertSame('application/json', $psr->getHeaderLine('Content-Type'));
        self::assertSame($body, (string) $psr->getBody());
    }

    public function testMountedRequestUsesTheFrameworkRelativePath(): void
    {
        $request = Request::create('/mounted' . self::TARGET, server: [
            'SCRIPT_NAME' => '/mounted/index.php',
            'SCRIPT_FILENAME' => '/var/www/mounted/index.php',
        ]);
        self::assertSame('/mounted', $request->getBaseUrl());

        $psr = $this->converter->toPsrRequest($request);

        self::assertSame(self::TARGET, $psr->getRequestTarget());
    }

    public function testAResponseKeepsItsStatusHeadersAndRawBody(): void
    {
        $response = new Response(409, ['X-Multi' => ['one', 'two'], 'Content-Type' => 'text/plain'], "body \x00", '1.1', 'Not today');

        $back = $this->converter->toHttpFoundationResponse($response);

        self::assertSame(409, $back->getStatusCode());
        self::assertStringStartsWith('HTTP/1.1 409 Not today', (string) $back);
        self::assertSame("body \x00", $back->getContent());
        self::assertSame(['one', 'two'], $back->headers->all('x-multi'));
        self::assertSame('text/plain', $back->headers->get('Content-Type'));
    }
}
