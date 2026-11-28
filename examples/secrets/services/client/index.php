<?php

use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

// The client's own routes: everything the Dapr handler does not own lands here.
$builder->fallback(new class(new InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($sidecar))) implements RequestHandlerInterface {
    public function __construct(private readonly InvokeHandler $handler) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === '/run') {
            // The secrets service's answer is the client's answer.
            try {
                return $this->handler->invokeMethod('GET', new AppId('secrets'), 'list-secrets');
            } catch (\Dapr\Exceptions\DaprException) {
                return new Response(
                    502,
                    ['Content-Type' => 'application/json'],
                    '{"errorCode":"ERR_SECRETS_UNAVAILABLE","message":"Secret service is unavailable"}',
                );
            }
        }

        return new Response(
            404,
            ['Content-Type' => 'application/json'],
            '{"errorCode":"ERR_NOT_FOUND","message":"No such route"}',
        );
    }
});
