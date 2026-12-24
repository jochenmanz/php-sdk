<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Actors\HealthCheck;
use Dapr\AppCallback\DaprAppBuilder;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class DaprAppHandlerTest extends AppHandlerTestCase
{
    public function testHealthAnswers200WhenHealthyAnd503WhenNot(): void
    {
        $broken = new class extends HealthCheck {
            #[\Override]
            public function doHealthCheck(): bool
            {
                return false;
            }
        };
        $request = $this->request('GET', '/healthz');

        self::assertSame(200, $this->handler()->handle($request)->getStatusCode());
        self::assertSame(503, $this->handler(static fn(DaprAppBuilder $b) => $b->healthCheck($broken))->handle($request)->getStatusCode());
    }

    public function testTheFallbackServesOtherPathsAndOtherMethods(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->fallback(self::app()));

        $path = $handler->handle($this->request('GET', '/orders'));
        $method = $handler->handle($this->request('POST', '/healthz'));

        self::assertSame(202, $path->getStatusCode());
        self::assertSame('GET /orders', (string) $path->getBody());
        self::assertSame('POST /healthz', (string) $method->getBody());
    }

    /** @return iterable<string, array{Closure(): mixed, string}> */
    public static function tokenSources(): iterable
    {
        yield 'getenv()' => [static fn(): bool => putenv('APP_API_TOKEN=secret'), 'secret'];
        yield '$_SERVER only (php-fpm with clear_env)' => [static fn(): string => $_SERVER['APP_API_TOKEN'] = 'secret', 'secret'];
        yield '$_ENV only (.env loader)' => [static fn(): string => $_ENV['APP_API_TOKEN'] = 'secret', 'secret'];
        yield 'a token that PHP takes for false' => [static fn(): bool => putenv('APP_API_TOKEN=0'), '0'];
    }

    #[DataProvider('tokenSources')]
    public function testEverythingButTheHealthCheckNeedsTheToken(Closure $set, string $token): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->fallback(self::app()));
        $set();
        try {
            self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
            foreach ([['GET', '/dapr/config', 200], ['GET', '/app', 202], ['POST', '/healthz', 202]] as [$method, $path, $status]) {
                foreach ([[], ['dapr-api-token' => 'wrong']] as $headers) {
                    $refused = $handler->handle($this->request($method, $path, headers: $headers));
                    self::assertSame(401, $refused->getStatusCode(), $path);
                    self::assertSame('ERR_UNAUTHORIZED', $this->json($refused)['errorCode'], $path);
                }
                $accepted = $handler->handle($this->request($method, $path, headers: ['dapr-api-token' => $token]));
                self::assertSame($status, $accepted->getStatusCode(), $path);
            }
        } finally {
            unset($_SERVER['APP_API_TOKEN'], $_ENV['APP_API_TOKEN']);
        }
    }

    public function testATokenThatTheAppDoesNotKnowIsReported(): void
    {
        $handler = $this->handler();
        $handler->handle($this->request('GET', '/dapr/config'));
        self::assertSame([], $this->logger->records);

        $handler->handle($this->request('GET', '/dapr/config', headers: ['dapr-api-token' => 'secret']));
        self::assertCount(1, $this->logger->records);
        self::assertStringContainsString('APP_API_TOKEN', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
    }

    public function testTheTraceContextIsRepeatedInEveryAnswer(): void
    {
        $trace = ['traceparent' => '00-abc-def-01', 'tracestate' => 'a=b'];
        $handler = $this->handler();
        $answers = [
            200 => $handler->handle($this->request('GET', '/healthz', headers: $trace)),
            404 => $handler->handle($this->request('GET', '/other', headers: $trace)),
            500 => $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/fail', headers: $trace)),
        ];
        putenv('APP_API_TOKEN=s3cret');
        $answers[401] = $handler->handle($this->request('GET', '/dapr/config', headers: $trace));

        foreach ($answers as $status => $response) {
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('00-abc-def-01', $response->getHeaderLine('traceparent'));
            self::assertSame('a=b', $response->getHeaderLine('tracestate'));
        }
    }

    public function testTheReentrancyTokenReachesTheActorCallsOfItsOwnCallbackOnly(): void
    {
        $handler = $this->handler(sidecar: [new Response(200, [], '"other"'), new Response(200, [], '"other"')]);
        $call = fn(string $method, array $headers = []): ResponseInterface => $handler->handle(
            $this->request('PUT', "/actors/CallbackActor/a1/method/{$method}", headers: $headers),
        );

        $relayed = $call('relay', ['Dapr-Reentrancy-Id' => 'turn-1']);
        $call('fail', ['Dapr-Reentrancy-Id' => 'turn-2']);
        // Work of a long-running process between two callbacks
        $this->client->actor->invoke(new ActorReference('other', 'CallbackActor'), 'whoAmI');

        self::assertSame('turn-1', $relayed->getHeaderLine('Dapr-Reentrancy-Id'));
        self::assertSame('turn-1', $this->sidecar->history[0]['request']->getHeaderLine('Dapr-Reentrancy-Id'));
        self::assertFalse($this->sidecar->history[1]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    private static function app(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(202, [], $request->getMethod() . ' ' . $request->getUri()->getPath());
            }
        };
    }
}
