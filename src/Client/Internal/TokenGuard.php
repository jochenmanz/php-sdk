<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Enforces the token policy on every request, after Guzzle has merged the client defaults with the call's options.
 *
 * @internal
 */
final class TokenGuard
{
    public const string HEADER = 'dapr-api-token';
    public const array PRIVATE_OPTIONS = ['allow_redirects' => false, 'debug' => false];

    public static function guardDefaultStack(mixed $handler, #[\SensitiveParameter] ?string $token): void
    {
        assert($handler instanceof HandlerStack, 'Guzzle creates a HandlerStack when no handler is configured.');
        $handler->unshift(self::middleware($token), 'dapr_token_options');
    }

    public static function guard(mixed $handler, #[\SensitiveParameter] ?string $token): mixed
    {
        if ($handler instanceof HandlerStack) {
            $stack = clone $handler;
            $stack->unshift(self::middleware($token), 'dapr_token_options');

            return $stack;
        }

        return is_callable($handler) ? self::middleware($token)($handler) : $handler;
    }

    /** @return \Closure(callable): \Closure */
    private static function middleware(#[\SensitiveParameter] ?string $token): \Closure
    {
        return static fn(callable $next): \Closure => static function (
            #[\SensitiveParameter]
            RequestInterface $request,
            #[\SensitiveParameter]
            array $options,
        ) use ($next, $token): PromiseInterface {
            // Enforce the policy after Guzzle has merged client defaults with the request's options. A per-call header
            // of any case must not replace the configured token, so the configured one is set again here.
            if ($token !== null) {
                $request = $request->withHeader(self::HEADER, $token);
            }
            if ($request->hasHeader(self::HEADER)) {
                $options = self::PRIVATE_OPTIONS + $options;
            }
            return self::requirePromise($next($request, $options));
        };
    }

    private static function requirePromise(mixed $result): PromiseInterface
    {
        if (!$result instanceof PromiseInterface) {
            throw new \UnexpectedValueException('A Guzzle request handler must return a promise.');
        }

        return $result;
    }
}
