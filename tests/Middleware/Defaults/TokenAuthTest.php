<?php

declare(strict_types=1);

namespace Dapr\Tests\Middleware\Defaults;

use Closure;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\Defaults\TokenAuth;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class TokenAuthTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_API_TOKEN');
        unset($_SERVER['APP_API_TOKEN'], $_ENV['APP_API_TOKEN']);
    }

    /** @return iterable<string, array{Closure(): TokenAuth}> */
    public static function tokenSources(): iterable
    {
        yield 'constructor argument' => [static fn(): TokenAuth => new TokenAuth('secret')];
        yield 'getenv()' => [static function (): TokenAuth {
            putenv('APP_API_TOKEN=secret');

            return new TokenAuth();
        }];
        yield '$_SERVER only (php-fpm with clear_env)' => [static function (): TokenAuth {
            $_SERVER['APP_API_TOKEN'] = 'secret';

            return new TokenAuth();
        }];
        yield '$_ENV only (.env loader)' => [static function (): TokenAuth {
            $_ENV['APP_API_TOKEN'] = 'secret';

            return new TokenAuth();
        }];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tokenSources')]
    public function testACallbackWithoutTheTokenIsRefusedWhereverTheTokenIsSet(Closure $auth): void
    {
        $middleware = $auth();

        $accepted = $middleware->request(new ServerRequest('POST', '/x', ['dapr-api-token' => 'secret']));
        self::assertSame('secret', $accepted->getHeaderLine('dapr-api-token'));
        $this->expectException(Unauthorized::class);
        $middleware->request(new ServerRequest('POST', '/x', ['dapr-api-token' => 'wrong']));
    }

    public function testTheSidecarsHealthProbeNeedsNoToken(): void
    {
        $context = new \Dapr\Client\ReentrancyTokenContext();
        $handler = new \Dapr\AppCallback\DaprAppBuilder()
            ->reentrancyTokenContext($context)
            ->middleware(\Dapr\Middleware\HttpMiddlewareConfiguration::defaults(
                new \Dapr\Middleware\Defaults\ActorToken($context),
                tokenAuth: new TokenAuth('secret'),
            ))
            ->build();

        self::assertSame(200, $handler->handle(new ServerRequest('GET', '/healthz'))->getStatusCode());
        foreach ([['GET', '/dapr/subscribe'], ['POST', '/healthz'], ['GET', '/healthz/x']] as [$method, $path]) {
            self::assertSame(401, $handler->handle(new ServerRequest($method, $path))->getStatusCode(), $path);
        }
    }

    public function testWithoutATokenEveryCallbackIsAccepted(): void
    {
        $request = new ServerRequest('POST', '/x');

        self::assertSame($request, new TokenAuth()->request($request));
    }
}
