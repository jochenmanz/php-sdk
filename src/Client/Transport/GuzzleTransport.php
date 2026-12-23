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
 * The default {@see SidecarTransport}: a Guzzle client, normally from {@see \Dapr\Client\DaprHttpClient}. It maps
 * Guzzle's failures to the SDK's exceptions, so no Guzzle exception reaches the caller.
 */
final readonly class GuzzleTransport implements PollableTransport
{
    public const string POLLED_OPTION = 'dapr_polled';

    public function __construct(
        private ClientInterface $client,
    ) {}

    /**
     * True for a client from {@see \Dapr\Client\DaprHttpClient}, whose cURL handle the scheduler polls. A Guzzle
     * client you built yourself is not polled: its calls are waited on blockingly.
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
        if ($options['unbounded'] ?? false) {
            // A subscription stays open as long as the sidecar sends; the client's total timeout must not cut it
            $guzzle[RequestOptions::TIMEOUT] = 0;
        }

        $transmission = new Transmission();
        $guzzle[RequestOptions::ON_STATS] = $this->recorder($transmission);

        // @mago-expect analysis:less-specific-nested-argument-type — the SDK's option shape is a subset of Guzzle's
        return $this->client->requestAsync($method, $path, $guzzle)->then(
            // A client built with `http_errors => false` fulfills with the error response: the contract still rejects it.
            // The sidecar never redirects and the client does not follow redirects, so a 3xx that is not the called
            // app's own answer means the call was not served: it must not read as a confirmed write or publish.
            static fn(ResponseInterface $response): ResponseInterface => $response->getStatusCode() >= 400
                || $response->getStatusCode() >= 300 && !($options['forwarded'] ?? false)
                    ? throw DaprException::fromResponse($response)
                    : $response,
            static fn(\Throwable $failure): never => throw self::translate($failure, $transmission),
        );
    }

    /**
     * @return \Closure(TransferStats): void
     */
    private function recorder(Transmission $transmission): \Closure
    {
        // The option of one request replaces the client's own, so that one is called from here
        // @mago-expect analysis:mixed-assignment — a client option is untyped; checked below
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
            // An answer that began but did not finish (its body timed out): the sidecar was reached and may have acted,
            // so it is not the retry-safe SidecarUnavailable
            $failure instanceof ResponseException => self::incomplete($failure),
            $failure instanceof ConnectException && $transmission->certainlyNotSent() => new ConnectionFailed(
                self::unreachable($failure),
                previous: $failure,
            ),
            $failure instanceof TransferException => new SidecarUnavailable(
                self::unreachable($failure),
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
     * An answer that began but did not finish (its body timed out): the sidecar was reached and may have acted, so it
     * is not the retry-safe {@see SidecarUnavailable}.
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
}
