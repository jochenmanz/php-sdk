<?php

declare(strict_types=1);

namespace Dapr\Tests\Middleware;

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

    public function testZeroTokenRequiresMatchingHeader(): void
    {
        $previous = getenv('APP_API_TOKEN');
        try {
            putenv('APP_API_TOKEN=0');
            $auth = new \Dapr\Middleware\Defaults\TokenAuth();
            foreach ([[], ['dapr-api-token' => 'wrong']] as $headers) {
                try {
                    $auth->request(new \GuzzleHttp\Psr7\ServerRequest('POST', '/', $headers));
                    self::fail('Expected unauthorized request');
                } catch (\Dapr\Exceptions\Http\Unauthorized) {
                    self::assertTrue(true);
                }
            }
            $request = new \GuzzleHttp\Psr7\ServerRequest('POST', '/', ['dapr-api-token' => '0']);
            self::assertSame($request, $auth->request($request));
        } finally {
            putenv($previous === false ? 'APP_API_TOKEN' : 'APP_API_TOKEN=' . $previous);
        }
    }
}
