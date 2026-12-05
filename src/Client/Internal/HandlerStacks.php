<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Scheduler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * The Guzzle handler stacks of {@see \Dapr\Client\DaprHttpClient}.
 *
 * @internal
 */
final class HandlerStacks
{
    private function __construct() {}

    /** Whether the SDK can own a cURL multi handle: `ext-curl` is optional, so Guzzle may have to use streams. */
    public static function curlUsable(): bool
    {
        return function_exists('curl_multi_exec') && function_exists('curl_exec');
    }

    /**
     * A stack over a cURL handle the SDK owns, which the scheduler polls while tasks wait.
     */
    public static function polled(?LoggerInterface $logger, int $retries, float $selectTimeout): HandlerStack
    {
        $ticker = new CurlTicker($selectTimeout);
        Scheduler::get()->attach($ticker);

        return self::withMiddleware(HandlerStack::create($ticker->handler()), $logger, $retries);
    }

    /**
     * Guzzle's own handler, for a PHP without cURL; its calls block. The middleware is the same as in
     * {@see polled()}.
     */
    public static function unpolled(?LoggerInterface $logger, int $retries): HandlerStack
    {
        return self::withMiddleware(HandlerStack::create(), $logger, $retries);
    }

    private static function withMiddleware(HandlerStack $stack, ?LoggerInterface $logger, int $retries): HandlerStack
    {
        if ($logger !== null) {
            $stack->push(self::logging($logger), 'dapr_log');
        }
        if ($retries > 0) {
            $stack->push(IdempotentRetry::middleware($retries), 'dapr_retry');
        }

        return $stack;
    }

    /**
     * @return callable(callable): callable
     */
    private static function logging(LoggerInterface $logger): callable
    {
        return static fn(callable $next): callable => static function (RequestInterface $request, array $options) use (
            $next,
            $logger,
        ): PromiseInterface {
            $started = hrtime(true);
            $context = static fn(?int $status): array => [
                'method' => $request->getMethod(),
                // The path only: query values (state metadata, configuration keys) stay out of the logs
                'uri' => $request->getUri()->getPath(),
                'status' => $status,
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
            ];

            /** @var PromiseInterface $promise */
            $promise = $next($request, $options);

            return $promise->then(static function (ResponseInterface $response) use (
                $logger,
                $context,
            ): ResponseInterface {
                $logger->debug(
                    'Dapr {method} {uri} answered {status} in {ms} ms',
                    $context($response->getStatusCode()),
                );

                return $response;
            }, static function (\Throwable $reason) use ($logger, $context): never {
                $logger->debug('Dapr {method} {uri} failed after {ms} ms: {error}', [
                    ...$context(null),
                    'error' => $reason::class,
                ]);

                throw $reason;
            });
        };
    }
}
