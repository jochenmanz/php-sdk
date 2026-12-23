<?php

declare(strict_types=1);

namespace Dapr\Tests\Middleware\Defaults;

use Dapr\Tests\Mocks\MockTransport;
use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use DI\ContainerBuilder;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ActorTokenTest extends TestCase
{
    public function testIncomingTokenIsPropagatedToOutgoingActorCallAndResponse(): void
    {
        $context = new ReentrancyTokenContext();
        $middleware = new ActorToken($context);
        $request = $middleware->request(new ServerRequest(
            'POST',
            '/actors/ActorType/actor-id/method/nestedCall',
            ['Dapr-Reentrancy-Id' => ['token-one', 'token-two']],
        ));
        $history = [];
        $transport = new MockTransport([new Response(200, body: 'null')]);
        $history = &$transport->history;

        $handler = new ActorHandler($transport, $context);
        $handler->invoke('POST', new ActorReference('actor-id', 'ActorType'), 'nestedCall');

        self::assertSame(
            ['token-one', 'token-two'],
            $history[0]['request']->getHeader('Dapr-Reentrancy-Id'),
        );
        self::assertSame(
            ['token-one', 'token-two'],
            $middleware->response(new Response())->getHeader('Dapr-Reentrancy-Id'),
        );
        self::assertTrue($request->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testRequestWithoutTokenClearsPreviouslyCapturedToken(): void
    {
        $context = new ReentrancyTokenContext();
        $context->setToken(['previous-token']);

        (new ActorToken($context))->request(new ServerRequest('GET', '/healthz'));

        self::assertFalse($context->hasToken());
    }

    public function testOutgoingActorCallOmitsHeaderWithoutToken(): void
    {
        $history = [];
        $transport = new MockTransport([new Response(200, body: 'null')]);
        $history = &$transport->history;

        $handler = new ActorHandler(
            $transport,
            new ReentrancyTokenContext(),
        );
        $handler->invoke('GET', new ActorReference('actor-id', 'ActorType'), 'nestedCall');

        self::assertFalse($history[0]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testDefaultContainerInjectsTheSharedTokenContextIntoActorHandler(): void
    {
        $context = new ReentrancyTokenContext();
        $history = [];
        $transport = new MockTransport([new Response(200, body: 'null')]);
        $history = &$transport->history;

        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/../../config.php');
        $builder->addDefinitions([
            \Dapr\Client\Transport\SidecarTransport::class => $transport,
            ReentrancyTokenContext::class => $context,
        ]);
        $container = $builder->build();
        $middlewareConfiguration = $container->get(HttpMiddlewareConfiguration::class);
        $incomingRequest = new ServerRequest(
            'POST',
            '/actors/ActorType/actor-id/method/nestedCall',
            ['Dapr-Reentrancy-Id' => 'nested-token'],
        );
        foreach ($middlewareConfiguration->requestMiddleware as $middleware) {
            $incomingRequest = $middleware->request($incomingRequest);
        }

        $handler = $container->get(ActorHandler::class);
        $handler->invoke('GET', new ActorReference('actor-id', 'ActorType'), 'nestedCall');

        self::assertSame(['nested-token'], $history[0]['request']->getHeader('Dapr-Reentrancy-Id'));

        $response = new Response();
        foreach ($middlewareConfiguration->responseMiddleware as $middleware) {
            $response = $middleware->response($response);
        }
        self::assertSame(['nested-token'], $response->getHeader('Dapr-Reentrancy-Id'));
    }

    public function testOverlappingFibersKeepReentrancyTokensIsolated(): void
    {
        $context = new ReentrancyTokenContext();
        $first = new \Fiber(function () use ($context): array {
            $context->setToken(['first-token']);
            \Fiber::suspend();
            return $context->getToken();
        });
        $second = new \Fiber(function () use ($context): array {
            $context->setToken(['second-token']);
            return $context->getToken();
        });

        $first->start();
        $second->start();

        self::assertSame(['second-token'], $second->getReturn());
        $first->resume();
        self::assertSame(['first-token'], $first->getReturn());
    }
}
