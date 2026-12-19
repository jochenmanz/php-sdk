<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Client\HttpMethod;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class InvokeHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Calls a method on another Dapr app and returns its decoded response body. Use {@see invokeMethod()} for the status and headers.
     *
     * A PSR-7 stream as `$data` is sent while the call blocks (see {@see invokeMethod()}).
     *
     * @param AppId|string $appId the target app ID, or an {@see AppId} with a namespace
     * @param string $as the type to hydrate the JSON response into; `mixed` keeps decoded JSON, and an empty or
     *                   body the app labels as something other than JSON comes back as the raw string (an empty body as null)
     * @param array<string, string|list<string>> $query query parameters for the called method
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     *
     * @throws DaprException when the sidecar or the called app answers with an error status
     * @throws \Dapr\Exceptions\MalformedResponse when a JSON (or unlabelled) response body is not valid JSON
     */
    // @mago-expect lint:excessive-parameter-list — target, body and the request options, all but two optional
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
        // After the wait, in the calling task: the hydration is the caller's code and may read the task's context
        $body = (string) $response->getBody();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return match (true) {
            $body === '' => null,
            $contentType !== '' && !str_contains($contentType, 'json') => $body,
            default => Hydrator::hydrate($as, ResponseJson::parse($response, $body, 'a JSON value')),
        };
    }

    /**
     * Calls a method on another Dapr app and returns the app's HTTP response.
     *
     * The body is sent as JSON. PSR-7 streams and strings with a non-JSON content type are sent unchanged. A PSR-7
     * stream is the caller's own, which cURL reads while the scheduler polls, so a call that sends one blocks like one
     * outside `Concurrent::all()`: the group's other tasks wait until it has been sent.
     * `$contentType` overrides any Content-Type header in `$metadata`.
     *
     * @param array<string, string|non-empty-array<array-key, string>> $metadata headers sent to the called app
     * @param array<string, string|list<string>> $query query parameters for the called method
     *
     * @throws DaprException when the sidecar or the called app answers with an error status
     */
    // @mago-expect lint:excessive-parameter-list — mirrors the HTTP request: method, target, body, headers, query, type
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
     * Waits for the call. A PSR-7 body is the caller's own stream, which cURL reads while it is polled, outside the
     * caller's task: that call is waited on blockingly, so nothing else touches the stream meanwhile.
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
        // The status that comes back is the called app's own, so a 3xx is its answer, not an unserved call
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
     * The metadata as headers, with `$contentType`, when given, replacing any `Content-Type` the metadata names.
     *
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
     * The request body: a stream as is, a string as is unless its content type is JSON, anything else JSON-encoded.
     *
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
