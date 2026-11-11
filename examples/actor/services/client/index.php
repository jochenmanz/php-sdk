<?php

require_once __DIR__.'/ICounter.php';

use Dapr\Actors\ActorProxy;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\PromiseHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;

// The client's own routes: everything the Dapr handler does not own lands here.
$builder->fallback(new class(new ActorProxy(new ActorHandler($sidecar, new PromiseHandler()), new NullLogger())) implements RequestHandlerInterface {
    public function __construct(private readonly ActorProxy $actorProxy) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($request->getMethod() === 'GET' && $path === '/') {
            return $this->json(200, [
                'links' => [
                    'Method Invoke' => 'GET /method/<actor-id>/<method>',
                    'Methods'       => [
                        'get_count'         => 'http://localhost:8080/method/hello_world/get_count',
                        'increment_and_get' => 'http://localhost:8080/method/hello_world/increment_and_get',
                    ],
                ],
            ]);
        }

        if ($request->getMethod() === 'GET' && preg_match('#^/method/([^/]+)/([^/]+)$#', $path, $route) === 1) {
            [, $actorId, $method] = $route;
            if (!method_exists(ICounter::class, $method)) {
                return $this->json(404, ['errorCode' => 'ERR_NOT_FOUND', 'message' => 'No such method']);
            }

            return $this->json(200, $this->actorProxy->get(ICounter::class, rawurldecode($actorId), 'Counter')->$method());
        }

        return $this->json(404, ['errorCode' => 'ERR_NOT_FOUND', 'message' => 'No such route']);
    }

    private function json(int $status, mixed $body): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
});
