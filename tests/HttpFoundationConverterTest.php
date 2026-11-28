<?php

declare(strict_types=1);

use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Both bridges hand the sidecar's calls to the PSR-7 handler through this converter, so what it drops or re-encodes
 * changes what the handler sees.
 */
class HttpFoundationConverterTest extends TestCase
{
    private const string TARGET = '/actors/a%3Ab/x%2Fy/method/do%20it?filter=a%2Bb&ids%5B%5D=1&ids%5B%5D=2';

    private HttpFoundationPsr7Converter $converter;

    #[\Override]
    protected function setUp(): void
    {
        $this->converter = new HttpFoundationPsr7Converter();
    }

    public function testRequestKeepsMethodEncodedPathQueryHeadersAndRawBody(): void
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

    public function testRequestSurvivesARoundTrip(): void
    {
        $body = "raw \x00 body";
        $request = Request::create(self::TARGET, 'POST', content: $body);
        $request->headers->set('X-Multi', ['one', 'two']);

        $back = $this->converter->toHttpFoundationRequest($this->converter->toPsrRequest($request));

        self::assertSame('POST', $back->getMethod());
        self::assertSame(self::TARGET, $back->getRequestUri());
        self::assertSame(['filter' => 'a+b', 'ids' => ['1', '2']], $back->query->all());
        self::assertSame(['one', 'two'], $back->headers->all('x-multi'));
        self::assertSame($body, $back->getContent());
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

    public function testRequestWithoutBodyAddsNoFormContentType(): void
    {
        $back = $this->converter->toHttpFoundationRequest(new ServerRequest('POST', 'http://localhost/job/x'));

        self::assertNull($back->headers->get('Content-Type'));
    }

    public function testResponseKeepsStatusReasonHeadersAndBody(): void
    {
        $psr = new PsrResponse(202, ['X-Multi' => ['one', 'two'], 'Content-Type' => 'application/json'], '{"status":"SUCCESS"}', reason: 'Taken');

        $response = $this->converter->toHttpFoundationResponse($psr);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame(['one', 'two'], $response->headers->all('x-multi'));
        self::assertSame('application/json', $response->headers->get('Content-Type'));
    }

    public function testResponseSurvivesARoundTrip(): void
    {
        $response = new Response("body \x00", 409, ['X-Multi' => ['one', 'two'], 'Content-Type' => 'text/plain']);

        $back = $this->converter->toHttpFoundationResponse($this->converter->toPsrResponse($response));

        self::assertSame(409, $back->getStatusCode());
        self::assertSame("body \x00", $back->getContent());
        self::assertSame(['one', 'two'], $back->headers->all('x-multi'));
        self::assertSame('text/plain', $back->headers->get('Content-Type'));
    }

    public function testStreamedResponsesAreRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->converter->toPsrResponse(new StreamedResponse(static fn() => null));
    }
}
