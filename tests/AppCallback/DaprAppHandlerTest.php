<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\HealthCheck;
use Dapr\AppCallback\CallbackRoute;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\ResponseMiddleware;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class BrokenHealth extends HealthCheck
{
    #[\Override]
    public function doHealthCheck(): bool
    {
        return false;
    }
}

final class AddHeader implements ResponseMiddleware
{
    #[\Override]
    public function response(ResponseInterface $response): ResponseInterface
    {
        return $response->withHeader('X-Test', 'seen');
    }
}

final class DaprAppHandlerTest extends AppHandlerTestCase
{
    public function testZeroApiTokenRequiresAMatchingHeader(): void
    {
        $previous = getenv('APP_API_TOKEN');
        putenv('APP_API_TOKEN=0');
        try {
            $handler = $this->handler();
            foreach ([[], ['dapr-api-token' => 'wrong']] as $headers) {
                self::assertSame(
                    401,
                    $handler->handle($this->request('GET', '/dapr/config', '', $headers))->getStatusCode(),
                );
            }
            self::assertSame(200, $handler->handle($this->request('GET', '/dapr/config', '', [
                'dapr-api-token' => '0',
            ]))->getStatusCode());
        } finally {
            putenv($previous === false ? 'APP_API_TOKEN' : 'APP_API_TOKEN=' . $previous);
        }
    }

    public function testHealthAnswers200WhenHealthyAnd503WhenNot(): void
    {
        self::assertSame(200, $this->handler()->handle($this->request('GET', '/healthz'))->getStatusCode());
        self::assertSame(
            503,
            $this->handler(fn(DaprAppBuilder $b) => $b->healthCheck(new BrokenHealth()))
                ->handle($this->request('GET', '/healthz'))
                ->getStatusCode(),
        );
    }

    public function testAThrowingResponseMiddlewareAnswers500(): void
    {
        $broken = new class implements ResponseMiddleware {
            public function response(ResponseInterface $response): ResponseInterface
            {
                throw new RuntimeException('secret detail');
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new Tracing()],
            responseMiddleware: [$broken, new AddHeader()],
        )));

        $response = $handler->handle($this->request('GET', '/healthz', headers: ['traceparent' => '00-abc-def-01']));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
        self::assertStringNotContainsString('secret detail', (string) $response->getBody());
        self::assertSame('00-abc-def-01', $response->getHeaderLine('traceparent'));
        self::assertSame('seen', $response->getHeaderLine('X-Test'), 'Remaining response middleware should still run');
    }

    public function testUnmatchedPathAnswers404Json(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/nothing/here'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ERR_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testMethodMismatchAnswers405WithAllowAndNoFallback(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/healthz'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertSame('ERR_METHOD_NOT_ALLOWED', $this->json($response)['errorCode']);
    }

    public function testTrailingSlashAndQueryStringFollowTheExactMatchingRules(): void
    {
        $handler = $this->handler();

        self::assertSame(404, $handler->handle($this->request('GET', '/healthz/'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz?probe=1'))->getStatusCode());
    }

    public function testFallbackServesUnmatchedPathsAndMethodMismatches(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(202, [], $request->getMethod() . ' ' . $request->getUri()->getPath());
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));

        $unmatched = $handler->handle($this->request('GET', '/orders'));
        $mismatch = $handler->handle($this->request('POST', '/healthz'));

        self::assertSame(202, $unmatched->getStatusCode());
        self::assertSame('GET /orders', (string) $unmatched->getBody());
        self::assertSame('POST /healthz', (string) $mismatch->getBody());
        self::assertSame(
            'application/json',
            $unmatched->getHeaderLine('Content-Type'),
            'Response middleware should run on fallback responses',
        );
    }

    public function testExceptionInTheFallbackIsMappedLikeAnyOtherFailure(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException("app failure \xFF");
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/x'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
    }

    public function testDeliberateErrorWithInvalidUtf8StillAnswersWithJson(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Dapr\Exceptions\Http\MalformedRequest("Invalid name: \xFF");
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/x'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'errorCode' => 'ERR_MALFORMED_REQUEST',
            'message' => "Invalid name: \u{FFFD}",
        ], $this->json($response));
    }

    public function testNotFoundThrownByTheFallbackAnswers404WithTheJsonErrorBody(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Dapr\Exceptions\Http\NotFound('no such order');
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/orders/7'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['errorCode' => 'ERR_NOT_FOUND', 'message' => 'no such order'], $this->json($response));
    }

    public function testApiTokenIsEnforcedOnEveryRouteIncludingFallbackExceptHealth(): void
    {
        putenv('APP_API_TOKEN=s3cret');
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));

        // The sidecar's app health check sends no token
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
        foreach (['/dapr/config', '/anything'] as $path) {
            $denied = $handler->handle($this->request('GET', $path));
            self::assertSame(401, $denied->getStatusCode(), $path);
            self::assertSame('ERR_UNAUTHORIZED', $this->json($denied)['errorCode'], $path);

            $wrong = $handler->handle($this->request('GET', $path, headers: ['dapr-api-token' => 'wrong']));
            self::assertSame(401, $wrong->getStatusCode(), $path);

            $allowed = $handler->handle($this->request('GET', $path, headers: ['dapr-api-token' => 's3cret']));
            self::assertSame(200, $allowed->getStatusCode(), $path);
        }
    }

    public function testTraceHeadersAreEchoedOnSuccessErrorsFallbackAndRejectedRequests(): void
    {
        $trace = ['traceparent' => '00-abc-def-01', 'tracestate' => 'a=b'];
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));
        $noFallback = $this->handler();
        $cases = [
            'success' => $handler->handle($this->request('GET', '/healthz', headers: $trace)),
            'fallback' => $handler->handle($this->request('GET', '/other', headers: $trace)),
            'not found' => $noFallback->handle($this->request('GET', '/other', headers: $trace)),
            'actor failure' => $noFallback->handle(
                $this->request('PUT', '/actors/CallbackActor/a1/method/fail', headers: $trace),
            ),
        ];
        putenv('APP_API_TOKEN=s3cret');
        $cases['unauthorized'] = $noFallback->handle($this->request('GET', '/healthz', headers: $trace));

        foreach ($cases as $name => $response) {
            self::assertSame('00-abc-def-01', $response->getHeaderLine('traceparent'), $name);
            self::assertSame('a=b', $response->getHeaderLine('tracestate'), $name);
        }
    }

    public function testResponseMiddlewareRunsOnErrorResponses(): void
    {
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new TokenAuth()],
            responseMiddleware: [new AddHeader()],
        )));

        self::assertSame('seen', $handler->handle($this->request('GET', '/nothing'))->getHeaderLine('X-Test'));
        self::assertSame(
            'seen',
            $handler->handle($this->request('PUT', '/actors/CallbackActor/a/method/fail'))->getHeaderLine('X-Test'),
        );
        putenv('APP_API_TOKEN=s3cret');
        self::assertSame('seen', $handler->handle($this->request('GET', '/healthz'))->getHeaderLine('X-Test'));
    }

    public function testReentrancyIdIsForwardedToOutboundActorCallsOfThatRequestOnly(): void
    {
        $handler = $this->handler(sidecar: [
            new Response(200, [], '"other"'),
            new Response(200, [], '"other"'),
            new Response(200, [], '"other"'),
        ]);

        $withId = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $without = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/relay'));

        self::assertSame(200, $withId->getStatusCode());
        self::assertSame(200, $without->getStatusCode());
        self::assertSame(['turn-1'], $this->sidecar->history[0]['request']->getHeader('Dapr-Reentrancy-Id'));
        self::assertFalse($this->sidecar->history[1]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testReentrancyIdDoesNotSurviveARequestThatThrew(): void
    {
        $handler = $this->handler(sidecar: [new Response(200, [], '"other"')]);

        $failed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $after = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/relay'));

        self::assertSame(500, $failed->getStatusCode());
        self::assertSame(200, $after->getStatusCode());
        self::assertCount(1, $this->sidecar->history);
        self::assertFalse($this->sidecar->history[0]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testReentrancyContextIsClearedWhenAuthRejectsBeforeTheActorTokenMiddleware(): void
    {
        $this->context->setToken(['left-over']);
        $handler = $this->handler();
        putenv('APP_API_TOKEN=s3cret');

        $response = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse($this->context->hasToken());
    }

    public function testOneHandlerServesConsecutiveRequestsWithoutLeakingState(): void
    {
        $handler = $this->handler();

        $first = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['traceparent' => '00-abc-def-01'],
        ));
        $second = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/whoAmI'));
        $third = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(500, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('"a1"', (string) $second->getBody());
        self::assertFalse($second->hasHeader('traceparent'));
        self::assertSame(200, $third->getStatusCode());
    }

    public function testRoutesAreTheHandlersOwnTableWithLiteralPathsFirst(): void
    {
        $routes = $this->handler()->routes();

        $described = array_map(static fn(CallbackRoute $r): string => implode('|', $r->methods) . ' ' . $r->path, $routes);
        self::assertEqualsCanonicalizing([
            'GET /dapr/config',
            'GET /healthz',
            'GET /dapr/subscribe',
            'DELETE /actors/{actorType}/{actorId}',
            'PUT /actors/{actorType}/{actorId}/method/{method}',
            'PUT /actors/{actorType}/{actorId}/method/timer/{name}',
            'PUT /actors/{actorType}/{actorId}/method/remind/{name}',
            'POST /job/{name}',
        ], $described);
        self::assertSame(['GET /dapr/config', 'GET /healthz', 'GET /dapr/subscribe'], array_slice($described, 0, 3));
    }
}
