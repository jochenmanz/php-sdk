<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Client\DaprClient;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use GuzzleHttp\ClientInterface;
use LogicException;

/**
 * Picks the one {@see ReentrancyTokenContext} that the incoming `ActorToken` middleware writes and the outbound
 * `ActorHandler` reads. If they differed, a reentrant actor call would not carry the incoming `Dapr-Reentrancy-Id`
 * and would deadlock behind the request in flight.
 *
 * @internal
 */
final class SharedTokenContext
{
    /**
     * @throws LogicException when the configured pieces do not share one context
     */
    public static function resolve(
        ?DaprClient $daprClient,
        ClientInterface|SidecarTransport|null $sidecar,
        ?ReentrancyTokenContext $explicit,
        ?HttpMiddlewareConfiguration $middleware,
    ): ReentrancyTokenContext {
        if ($daprClient !== null && $sidecar !== null) {
            throw new LogicException(
                'daprClient() and httpClient() or transport() both replace the sidecar client; use only one',
            );
        }

        $context = $daprClient === null ? $explicit : self::contextOf($daprClient, $explicit);
        $context ??= new ReentrancyTokenContext();
        self::assertMiddlewareShares($middleware, $context);

        return $context;
    }

    private static function contextOf(DaprClient $daprClient, ?ReentrancyTokenContext $explicit): ReentrancyTokenContext
    {
        $context = $daprClient->actor->getReentrancyTokenContext() ?? throw new LogicException(
            'The DaprClient passed to daprClient() has an ActorHandler without a ReentrancyTokenContext, so '
            . 'reentrant actor calls could not forward Dapr-Reentrancy-Id. Build its ActorHandler with one.',
        );
        if ($explicit !== null && $explicit !== $context) {
            throw new LogicException(
                'reentrancyTokenContext() differs from the context of the ActorHandler in daprClient()',
            );
        }

        return $context;
    }

    private static function assertMiddlewareShares(
        ?HttpMiddlewareConfiguration $middleware,
        ReentrancyTokenContext $context,
    ): void {
        $all = [...($middleware->requestMiddleware ?? []), ...($middleware->responseMiddleware ?? [])];
        // @mago-expect analysis:mixed-assignment — Middleware arrays accept mixed entries; narrow each value with instanceof.
        foreach ($all as $candidate) {
            if ($candidate instanceof ActorToken && $candidate->tokenContext !== $context) {
                throw new LogicException(
                    'An ActorToken in middleware() uses a different ReentrancyTokenContext than the actor handler. '
                    . 'Pass the same instance to reentrancyTokenContext().',
                );
            }
        }
    }
}
