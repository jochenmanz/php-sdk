<?php

declare(strict_types=1);

namespace Dapr\Bridge\HttpFoundation;

use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Uri;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Converts between Symfony HttpFoundation and PSR-7 messages in both directions, for the Symfony and Laravel bridges.
 *
 * Dapr callbacks are small requests with no uploads, so files and streamed responses are out of scope. The request
 * target keeps its percent-encoding, which the handler's path matching decodes itself.
 */
final readonly class HttpFoundationPsr7Converter
{
    public function toPsrRequest(Request $request): ServerRequestInterface
    {
        $uri = new Uri($request->getSchemeAndHttpHost() . $request->getRequestUri());

        return new ServerRequest(
            $request->getMethod(),
            $uri->withPath($request->getPathInfo()),
            self::headerLines($request->headers->all()),
            $request->getContent(),
            substr($request->getProtocolVersion() ?? 'HTTP/1.1', strlen('HTTP/')),
            $request->server->all(),
        )
            ->withQueryParams($request->query->all())
            ->withCookieParams($request->cookies->all());
    }

    /** @internal */
    public function toHttpFoundationRequest(ServerRequestInterface $request): Request
    {
        $converted = Request::create(
            (string) $request->getUri(),
            $request->getMethod(),
            [],
            $request->getCookieParams(),
            [],
            $request->getServerParams(),
            (string) $request->getBody(),
        );
        // create() adds default headers, such as a form content type, that the message does not carry.
        $converted->headers->replace($request->getHeaders());

        return $converted;
    }

    /** @internal */
    public function toPsrResponse(Response $response): ResponseInterface
    {
        $content = $response->getContent();
        if ($content === false) {
            throw new LogicException('A streamed or file response cannot be converted to PSR-7');
        }

        return new PsrResponse(
            $response->getStatusCode(),
            self::headerLines($response->headers->all()),
            $content,
            $response->getProtocolVersion(),
        );
    }

    public function toHttpFoundationResponse(ResponseInterface $response): Response
    {
        $converted = new Response((string) $response->getBody(), $response->getStatusCode(), $response->getHeaders());
        if ($response->getReasonPhrase() !== '') {
            $converted->setStatusCode($response->getStatusCode(), $response->getReasonPhrase());
        }
        $converted->setProtocolVersion($response->getProtocolVersion());

        return $converted;
    }

    /**
     * @param array<array-key, list<string|null>> $headers
     *
     * @return array<array-key, list<string>>
     */
    private static function headerLines(array $headers): array
    {
        return array_map(static fn(array $values): array => array_map(strval(...), $values), $headers);
    }
}
