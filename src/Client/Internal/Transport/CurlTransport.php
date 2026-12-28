<?php

declare(strict_types=1);

namespace Dapr\Client\Internal\Transport;

use Dapr\Client\Internal\CallPolicy;
use Dapr\Client\Internal\CurlCalls;
use Dapr\Client\Internal\CurlRequest;
use Dapr\Client\Internal\HeaderFields;
use Dapr\Client\Internal\StreamedCall;
use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Concurrency\Internal\SwooleHooks;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Secret;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

/**
 * Default {@see SidecarTransport}: talks HTTP to the sidecar with `ext-curl`. It keeps connections open for the next
 * calls, sends several at the same time and never follows a redirect, which could take the API token elsewhere.
 *
 * @internal
 */
final readonly class CurlTransport implements PollableTransport
{
    /** Default total call timeout in seconds. */
    public const float DEFAULT_TIMEOUT = 60.0;

    public const float DEFAULT_CONNECT_TIMEOUT = 5.0;

    /** Longest timeout in seconds; cURL counts milliseconds in 32 bits. */
    private const float LONGEST_TIMEOUT = 2_000_000.0;

    /** From this body size on, the sidecar may refuse a call before the body is sent. */
    private const int LARGE_BODY = 1 << 20;

    private HeaderFields $headers;
    private CallPolicy $policy;
    private CurlCalls $calls;
    private int $timeout;
    private int $connectTimeout;

    /**
     * @param SidecarConfig $sidecar its HTTP endpoint and API token are used
     * @param ?float $timeout total call timeout in seconds (`null` for no limit). A streamed call may take longer, but fails
     *                        after this time without any progress
     * @param float $connectTimeout seconds to wait for the connection (`0` for 300)
     * @param ?LoggerInterface $logger gets one debug line per call
     * @param int $retries retry count for idempotent calls (GET, PUT, DELETE, HEAD, OPTIONS) on missing response or
     *                     `503` with exponential backoff. POST and PATCH are never retried. Deletes carrying an ETag
     *                     are retried only on `503`
     *
     * @throws \InvalidArgumentException when a timeout is negative, not finite or shorter than a millisecond
     */
    public function __construct(
        private SidecarConfig $sidecar,
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
    ) {
        $this->timeout = self::milliseconds($timeout ?? 0.0);
        $this->connectTimeout = self::milliseconds($connectTimeout);
        $this->headers = new HeaderFields([
            'User-Agent' => 'DaprPHPSDK/v2.0',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], $sidecar->apiToken);
        $this->policy = new CallPolicy($retries, $logger);
        $this->calls = new CurlCalls($this->policy);
        Scheduler::get()->attach($this->calls);
    }

    /**
     * @internal {@see \Dapr\Client\DaprClient::create()} checks its settings with it
     *
     * @throws \InvalidArgumentException
     */
    public static function milliseconds(float $seconds): int
    {
        if ($seconds !== 0.0 && !($seconds >= 0.001 && $seconds <= self::LONGEST_TIMEOUT)) {
            throw new \InvalidArgumentException("A timeout of {$seconds} seconds is not possible");
        }

        return (int) ($seconds * 1000);
    }

    public function address(): string
    {
        return $this->sidecar->httpEndpoint;
    }

    #[\Override]
    public function isPolled(): bool
    {
        return true;
    }

    /**
     * @throws \LogicException while Swoole's cURL hooks are on
     * @throws \InvalidArgumentException when the path is not percent-encoded, or the method or a header field is not valid
     */
    #[\Override]
    public function request(string $method, string $path, #[\SensitiveParameter] array $options = []): PromiseInterface
    {
        SwooleHooks::refuseCurl();
        $body = $options['body'] ?? '';
        $isStreamed = $options['stream'] ?? false;
        $request = new CurlRequest(
            $method,
            rtrim($this->sidecar->httpEndpoint, '/') . CurlRequest::target($path, $options['query'] ?? ''),
            $path,
            $this->headers->with($options['headers'] ?? []),
            $body,
            $isStreamed ? 0 : $this->timeout,
            $this->connectTimeout,
            is_string($body) ? strlen($body) >= self::LARGE_BODY : self::mayBeLarge($body),
        );
        $forwarded = $options['forwarded'] ?? false;
        if (!$isStreamed) {
            return $this->calls->start($request, $forwarded);
        }
        try {
            /** @var PromiseInterface<ResponseInterface> */
            return Create::promiseFor(StreamedCall::send($request, $this->policy, $forwarded, $this->timeout));
        } catch (DaprException $failure) {
            /** @var PromiseInterface<ResponseInterface> */
            return Create::rejectionFor($failure);
        }
    }

    private static function mayBeLarge(StreamInterface $body): bool
    {
        return !$body->isSeekable() || ($body->getSize() ?? self::LARGE_BODY) >= self::LARGE_BODY;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->sidecar->httpEndpoint,
            'apiToken' => Secret::hide($this->sidecar->apiToken),
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
            'retries' => $this->policy->retries,
        ];
    }
}
