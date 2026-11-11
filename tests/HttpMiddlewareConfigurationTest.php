<?php

declare(strict_types=1);

use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use PHPUnit\Framework\TestCase;

class HttpMiddlewareConfigurationTest extends TestCase
{
    public function testDefaultStackRunsTracingAuthAndReentrancyOnRequestsAndJsonThenReentrancyOnResponses(): void
    {
        $reentrancy = new ActorToken(new ReentrancyTokenContext());

        $stack = HttpMiddlewareConfiguration::defaults($reentrancy);

        self::assertSame(
            [Tracing::class, TokenAuth::class, ActorToken::class],
            array_map(get_debug_type(...), $stack->requestMiddleware),
        );
        self::assertSame(
            [ApplicationJson::class, ActorToken::class],
            array_map(get_debug_type(...), $stack->responseMiddleware),
        );
    }

    public function testBothSidesShareTheOneReentrancyMiddlewareSoTheyShareItsContext(): void
    {
        $reentrancy = new ActorToken(new ReentrancyTokenContext());

        $stack = HttpMiddlewareConfiguration::defaults($reentrancy);

        self::assertSame($reentrancy, $stack->requestMiddleware[2]);
        self::assertSame($reentrancy, $stack->responseMiddleware[1]);
    }

    public function testAFrameworkCanSupplyItsOwnMiddlewareInstances(): void
    {
        $tracing = new Tracing();
        $auth = new TokenAuth();
        $json = new ApplicationJson();

        $stack = HttpMiddlewareConfiguration::defaults(new ActorToken(new ReentrancyTokenContext()), $tracing, $auth, $json);

        self::assertSame($tracing, $stack->requestMiddleware[0]);
        self::assertSame($auth, $stack->requestMiddleware[1]);
        self::assertSame($json, $stack->responseMiddleware[0]);
    }
}
