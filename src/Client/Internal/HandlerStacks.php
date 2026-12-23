<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Internal\Scheduler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final class HandlerStacks
{
    private function __construct() {}

    /** Whether `ext-curl` multi handles are available; otherwise Guzzle falls back to blocking streams. */
    public static function curlUsable(): bool
    {
        return function_exists('curl_multi_exec') && function_exists('curl_exec');
    }

    public static function polled(?LoggerInterface $logger, int $retries, float $selectTimeout): HandlerStack
    {
        $ticker = new CurlTicker($selectTimeout);
        Scheduler::get()->attach($ticker);

        return self::withMiddleware(HandlerStack::create($ticker->handler()), $logger, $retries);
    }

    /**
     * Default Guzzle handler for PHP builds without cURL; calls block. Uses the same middleware stack as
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
            $started = (int) hrtime(true);
            $log = static function (mixed $outcome) use ($request, $logger, $started): void {
                new CallLog($logger)->ended($request->getMethod(), $request->getUri()->getPath(), $started, $outcome);
            };
            /** @var PromiseInterface $promise */
            $promise = $next($request, $options);

            return $promise->then(static function (ResponseInterface $response) use ($log): ResponseInterface {
                $log($response);

                return $response;
            }, static function (\Throwable $reason) use ($log): never {
                $log($reason);

                throw $reason;
            });
        };
    }
}
