<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\AppId;
use Dapr\Client\HttpMethod;
use Dapr\Client\Internal\PromiseHandler;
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
     * @param AppId|string $appId the target app ID, or an {@see AppId} with a namespace
     * @param string $as the type to hydrate the JSON response into; `mixed` keeps decoded JSON, and an empty or
     *                   body the app labels as something other than JSON comes back as the raw string (an empty body as null)
     * @param array<string, string|list<string>> $query query parameters for the called method
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     *
     * @throws DaprException when the sidecar or the called app answers with an error status
     * @throws \JsonException when a JSON (or unlabelled) response body is not valid JSON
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
        return Await::on(
            $this->invokeRequest($appId, $methodName, $data, $httpMethod, $as, $query, $headers),
            $this->transport,
        );
    }

    /**
     * @param array<string, string|list<string>> $query
     * @param array<string, string|non-empty-array<array-key, string>> $headers
     *
     * @return PromiseInterface<mixed> rejects with what {@see invoke()} throws
     */
    // @mago-expect lint:excessive-parameter-list — target, body and the request options, all but two optional
    private function invokeRequest(
        AppId|string $appId,
        string $methodName,
        mixed $data = null,
        HttpMethod|string $httpMethod = HttpMethod::Post,
        string $as = 'mixed',
        array $query = [],
        array $headers = [],
    ): PromiseInterface {
        $appId = is_string($appId) ? new AppId($appId) : $appId;

        return PromiseHandler::handle(
            $this->invokeMethodRequest($httpMethod, $appId, $methodName, $data, $headers, $query),
            static function (ResponseInterface $response) use ($as): mixed {
                $body = (string) $response->getBody();
                $contentType = strtolower($response->getHeaderLine('Content-Type'));

                return match (true) {
                    $body === '' => null,
                    $contentType !== '' && !str_contains($contentType, 'json') => $body,
                    default => Hydrator::hydrate($as, JsonHelper::decode($body)),
                };
            },
        );
    }

    /**
     * Calls a method on another Dapr app and returns the app's HTTP response.
     *
     * The body is sent as JSON. PSR-7 streams and strings with a non-JSON content type are sent unchanged.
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
        return Await::on(
            $this->invokeMethodRequest($httpMethod, $appId, $methodName, $data, $metadata, $query, $contentType),
            $this->transport,
        );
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
        $headers = $metadata;
        if ($contentType !== null) {
            $headers = array_filter(
                $headers,
                static fn(string $name): bool => strcasecmp($name, 'Content-Type') !== 0,
                ARRAY_FILTER_USE_KEY,
            );
            $headers['Content-Type'] = $contentType;
        }
        $effectiveType = array_change_key_case($headers, CASE_LOWER)['content-type'] ?? null;
        $effectiveType = is_array($effectiveType) ? implode(', ', $effectiveType) : $effectiveType;
        // The status that comes back is the called app's own, so a 3xx is its answer, not an unserved call
        $options = ['headers' => $headers, 'forwarded' => true];
        $body = match (true) {
            $data === null => null,
            $data instanceof StreamInterface => $data,
            is_string($data) && $effectiveType !== null && !str_contains(strtolower($effectiveType), 'json') => $data,
            default => JsonHelper::encode($data),
        };
        if ($body !== null) {
            $options['body'] = $body;
        }
        if ($query !== []) {
            $options['query'] = $query;
        }
        $appId = rawurlencode($appId->getAddress());
        $methodName = str_replace('%2F', '/', rawurlencode($methodName));

        return PromiseHandler::handle($this->transport->request(
            $httpMethod instanceof HttpMethod ? $httpMethod->value : strtoupper($httpMethod),
            "/v1.0/invoke/{$appId}/method/{$methodName}",
            $options,
        ));
    }
}
