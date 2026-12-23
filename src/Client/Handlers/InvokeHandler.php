<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Client\HttpMethod;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class InvokeHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Invokes a method on another Dapr app and returns the decoded response body. Use {@see invokeMethod()} to inspect
     * the status code or headers.
     *
     * Passing a PSR-7 stream as `$data` blocks the calling group while sending (see {@see invokeMethod()}).
     *
     * @param AppId|string $appId target app ID, or an {@see AppId} with a namespace
     * @param string $as target type for JSON hydration (`mixed` returns decoded JSON). Non-JSON responses are returned
     *                   verbatim; empty bodies return `null`.
     * @param array<string, string|list<string>> $query
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     *
     * @throws DaprException when the sidecar or target app returns an error status
     * @throws \Dapr\Exceptions\MalformedResponse when a JSON (or unlabeled) response body is invalid JSON
     */
    // @mago-expect lint:excessive-parameter-list — target, body, and request options (all optional except target/method)
    public function invoke(
        AppId|string $appId,
        string $methodName,
        mixed $data = null,
        HttpMethod|string $httpMethod = HttpMethod::Post,
        string $as = 'mixed',
        array $query = [],
        array $headers = [],
    ): mixed {
        $appId = is_string($appId) ? new AppId($appId) : $appId;
        $response = $this->settle(
            $this->invokeMethodRequest($httpMethod, $appId, $methodName, $data, $headers, $query),
            $data,
        );
        // Hydrate after awaiting so user code runs in the calling task and sees its context.
        $body = (string) $response->getBody();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return match (true) {
            $body === '' => null,
            $contentType !== '' && !str_contains($contentType, 'json') => $body,
            default => Hydrator::hydrate($as, ResponseJson::parse($response, $body, 'a JSON value')),
        };
    }

    /**
     * Invokes a method on another Dapr app and returns the raw PSR-7 response.
     *
     * Payloads are JSON-encoded; PSR-7 streams and strings with non-JSON content types are sent verbatim.
     * Because cURL reads caller-owned streams outside the calling task while polling, sending a PSR-7 stream blocks
     * the entire `Concurrent::all()` group until the request body is sent.
     * `$contentType` overrides any `Content-Type` header in `$metadata`.
     *
     * @param array<string, string|non-empty-array<array-key, string>> $metadata HTTP headers forwarded to the target app
     * @param array<string, string|list<string>> $query
     *
     * @throws DaprException when the sidecar or target app returns an error status
     */
    // @mago-expect lint:excessive-parameter-list — mirrors HTTP request fields: method, target, body, headers, query, type
    public function invokeMethod(
        HttpMethod|string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
        array $query = [],
        ?string $contentType = null,
    ): ResponseInterface {
        return $this->settle(
            $this->invokeMethodRequest($httpMethod, $appId, $methodName, $data, $metadata, $query, $contentType),
            $data,
        );
    }

    /**
     * Blocks when sending a caller-owned PSR-7 stream so nothing else touches the stream while cURL reads it.
     *
     * @param PromiseInterface<ResponseInterface> $request
     */
    private function settle(PromiseInterface $request, mixed $data): ResponseInterface
    {
        return $data instanceof StreamInterface ? $request->wait() : Await::on($request, $this->transport);
    }

    /**
     * @param array<string, string|non-empty-array<array-key, string>> $metadata
     * @param array<string, string|list<string>> $query
     *
     * @return PromiseInterface<ResponseInterface>
     */
    // @mago-expect lint:excessive-parameter-list — mirrors the HTTP request: method, target, body, headers, query, type
    private function invokeMethodRequest(
        HttpMethod|string $httpMethod,
        AppId $appId,
        string $methodName,
        mixed $data = null,
        array $metadata = [],
        array $query = [],
        ?string $contentType = null,
    ): PromiseInterface {
        $headers = self::headers($metadata, $contentType);
        // Preserve 3xx statuses from the invoked app rather than treating them as unserved sidecar responses.
        $options = ['headers' => $headers, 'forwarded' => true];
        $body = self::body($data, $headers);
        if ($body !== null) {
            $options['body'] = $body;
        }
        if ($query !== []) {
            $options['query'] = $query;
        }
        $appId = PathSegment::encode($appId->getAddress(), 'appId');
        $methodName = PathSegment::encodePath($methodName, 'methodName');

        return $this->transport->request(
            $httpMethod instanceof HttpMethod ? $httpMethod->value : strtoupper($httpMethod),
            "/v1.0/invoke/{$appId}/method/{$methodName}",
            $options,
        );
    }

    /**
     * @param array<string, string|non-empty-array<array-key, string>> $metadata
     *
     * @return array<string, string|non-empty-array<array-key, string>>
     */
    private static function headers(array $metadata, ?string $contentType): array
    {
        if ($contentType === null) {
            return $metadata;
        }
        $headers = array_filter(
            $metadata,
            static fn(string $name): bool => strcasecmp($name, 'Content-Type') !== 0,
            ARRAY_FILTER_USE_KEY,
        );
        $headers['Content-Type'] = $contentType;

        return $headers;
    }

    /**
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     */
    private static function body(mixed $data, array $headers): StreamInterface|string|null
    {
        $effectiveType = array_change_key_case($headers, CASE_LOWER)['content-type'] ?? null;
        $effectiveType = is_array($effectiveType) ? implode(', ', $effectiveType) : $effectiveType;

        return match (true) {
            $data === null => null,
            $data instanceof StreamInterface => $data,
            is_string($data) && $effectiveType !== null && !str_contains(strtolower($effectiveType), 'json') => $data,
            default => JsonHelper::encode($data),
        };
    }
}
