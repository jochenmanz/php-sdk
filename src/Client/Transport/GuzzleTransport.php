<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

use Dapr\Client\Internal\Transmission;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;

/**
 * Default {@see SidecarTransport} backed by Guzzle (typically created by {@see \Dapr\Client\DaprHttpClient}).
 * Translates Guzzle exceptions into SDK exceptions so none leak to callers.
 */
final readonly class GuzzleTransport implements PollableTransport
{
    public const string POLLED_OPTION = 'dapr_polled';

    public function __construct(
        private ClientInterface $client,
    ) {}

    /**
     * Returns `true` for clients created by {@see \Dapr\Client\DaprHttpClient}, whose cURL handle the scheduler polls.
     * Custom Guzzle clients are not polled and block when awaited.
     */
    #[\Override]
    public function isPolled(): bool
    {
        return $this->client instanceof Client && $this->client->getConfig(self::POLLED_OPTION) === true;
    }

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $guzzle = [];
        if (array_key_exists('body', $options)) {
            $guzzle[RequestOptions::BODY] = $options['body'];
        }
        if (array_key_exists('query', $options)) {
            $guzzle[RequestOptions::QUERY] = $options['query'];
        }
        if (array_key_exists('headers', $options)) {
            $guzzle[RequestOptions::HEADERS] = $options['headers'];
        }
        if ($options['stream'] ?? false) {
            $guzzle[RequestOptions::STREAM] = true;
        }

        $transmission = new Transmission();
        $guzzle[RequestOptions::ON_STATS] = $this->recorder($transmission);

        // @mago-expect analysis:less-specific-nested-argument-type — SDK option shape is a subset of Guzzle's
        return $this->client->requestAsync($method, $path, $guzzle)->then(
            // Clients configured with `http_errors => false` resolve on error statuses; enforce the contract here.
            // The sidecar does not redirect and redirects are disabled, so any non-forwarded 3xx means the call was
            // not served and must not look like a confirmed write or publish.
            static fn(ResponseInterface $response): ResponseInterface => match (intdiv(
                $response->getStatusCode(),
                100,
            )) {
                2 => $response,
                3 => $options['forwarded'] ?? false ? $response : throw DaprException::fromResponse($response),
                default => throw DaprException::fromResponse($response),
            },
            static fn(\Throwable $failure): never => throw self::translate($failure, $transmission),
        );
    }

    /**
     * @return \Closure(TransferStats): void
     */
    private function recorder(Transmission $transmission): \Closure
    {
        // Per-request on_stats overrides the client default, so forward to the client callback as well.
        // @mago-expect analysis:mixed-assignment — client config options are untyped; validated below
        $own = $this->client instanceof Client ? $this->client->getConfig(RequestOptions::ON_STATS) : null;

        return static function (TransferStats $stats) use ($transmission, $own): void {
            $transmission->record($stats);
            if (is_callable($own)) {
                $own($stats);
            }
        };
    }

    private static function translate(\Throwable $failure, Transmission $transmission): \Throwable
    {
        return match (true) {
            $failure instanceof BadResponseException => DaprException::fromResponse($failure->getResponse(), $failure),
            // Partial response (e.g., body timed out): the sidecar was reached and may have acted, so do not throw SidecarUnavailable.
            $failure instanceof ResponseException => self::incomplete($failure),
            $failure instanceof ConnectException && $transmission->certainlyNotSent() => new ConnectionFailed(
                self::unreachable($failure),
                previous: $failure,
            ),
            $failure instanceof TransferException => new SidecarUnavailable(
                $transmission->isRepetitionRefused()
                    ? 'The connection was lost before an answer arrived. Whether the call was executed is unknown.'
                    : self::unreachable($failure),
                previous: $failure,
            ),
            default => $failure,
        };
    }

    private static function unreachable(\Throwable $failure): string
    {
        return "The Dapr sidecar could not be reached: {$failure->getMessage()}";
    }

    /**
     * Translates a partial response failure (e.g., body timeout). The sidecar was reached and may have acted, so this
     * is not a retry-safe {@see SidecarUnavailable}.
     */
    private static function incomplete(ResponseException $failure): DaprException
    {
        $status = $failure->getResponse()->getStatusCode();

        return new DaprException(
            "The Dapr sidecar's answer did not complete: {$failure->getMessage()}",
            $status,
            $failure,
            statusCode: $status,
        );
    }

    /**
     * @return array<string, mixed> without the configuration of the client, which holds the API token
     */
    public function __debugInfo(): array
    {
        return ['client' => $this->client::class];
    }
}
