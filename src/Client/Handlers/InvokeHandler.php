<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Client\HttpMethod;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Tracing\Internal\TracedCall;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

final class InvokeHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Invokes a method on another Dapr app and returns the decoded response body. Use {@see invokeMethod()} to inspect
     * the status code or headers.
     *
     * Passing a PSR-7 stream as `$data` blocks the calling group while sending (see {@see invokeMethod()}).
     *
     * @template T of object
     *
     * @param AppId|string $appId target app ID, or an {@see AppId} with a namespace
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the response. `mixed` gives decoded
     *        JSON, or the body as a string when it is not JSON. An empty body gives `null`.
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     * @param array<string, string|list<string>> $query
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws DaprException when the sidecar or target app returns an error status
     * @throws \InvalidArgumentException when the response does not fit `$as`
     * @throws \Dapr\Exceptions\MalformedResponse when a JSON (or unlabeled) response body is invalid JSON
     */
    // @mago-expect lint:excessive-parameter-list — target, body, and request options (all optional except target/method)
    public function invoke(
        AppId|string $appId,
        string $methodName,
        mixed $data = null,
        HttpMethod|string $httpMethod = HttpMethod::Post,
        string $as = 'mixed',
        array $headers = [],
        array $query = [],
    ): mixed {
        $response = $this->invokeMethod($httpMethod, $appId, $methodName, $data, $headers, $query);
        $body = (string) $response->getBody();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return Hydrator::hydrate($as, match (true) {
            $body === '' => null,
            $contentType !== '' && !str_contains($contentType, 'json') => $body,
            default => ResponseJson::parse($response, $body, 'a JSON value'),
        });
    }

    /**
     * Invokes a method on another Dapr app and returns the raw PSR-7 response.
     *
     * Payloads are JSON-encoded; PSR-7 streams and strings with non-JSON content types are sent verbatim.
     * Because cURL reads caller-owned streams outside the calling task while polling, sending a PSR-7 stream blocks
     * the entire `Concurrent::all()` group until the request body is sent.
     * `$contentType` overrides any `Content-Type` in `$headers`.
     *
     * @param AppId|string $appId target app ID, or an {@see AppId} with a namespace
     * @param array<string, string|non-empty-array<array-key, string>> $headers HTTP headers forwarded to the target app
     * @param array<string, string|list<string>> $query
     *
     * @throws DaprException when the sidecar or target app returns an error status
     */
    // @mago-expect lint:excessive-parameter-list — mirrors HTTP request fields: method, target, body, headers, query, type
    public function invokeMethod(
        HttpMethod|string $httpMethod,
        AppId|string $appId,
        string $methodName,
        mixed $data = null,
        array $headers = [],
        array $query = [],
        ?string $contentType = null,
    ): ResponseInterface {
        $headers = self::headers($headers, $contentType);
        // Preserve 3xx statuses from the invoked app rather than treating them as unserved sidecar responses.
        $options = ['headers' => $headers, 'forwarded' => true];
        $body = self::body($data, $headers);
        if ($body !== null) {
            $options['body'] = $body;
        }
        if ($query !== []) {
            $options['query'] = $query;
        }
        $appId = PathSegment::encode(is_string($appId) ? $appId : $appId->getAddress(), 'appId');
        $methodName = PathSegment::encodePath($methodName, 'methodName');

        $request = TracedCall::send(
            $this->transport,
            $httpMethod instanceof HttpMethod ? $httpMethod->value : strtoupper($httpMethod),
            "/v1.0/invoke/{$appId}/method/{$methodName}",
            $options,
        );

        // Block when sending a caller-owned stream so nothing else touches the stream while cURL reads it.
        return $data instanceof StreamInterface ? $request->wait() : Await::on($request, $this->transport);
    }

    /**
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     *
     * @return array<string, string|non-empty-array<array-key, string>>
     */
    private static function headers(array $headers, ?string $contentType): array
    {
        if ($contentType === null) {
            return $headers;
        }
        $headers = array_filter(
            $headers,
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
