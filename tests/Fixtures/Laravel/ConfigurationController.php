<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\Defaults\TokenAuth;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfigurationController
{
    public function __construct(
        private ConfigurationReceiver $receiver,
        private HttpFoundationPsr7Converter $converter,
        private TokenAuth $tokenAuth,
    ) {}

    public function __invoke(Request $request): Response
    {
        $psrRequest = $this->converter->toPsrRequest($request);
        try {
            $this->tokenAuth->request($psrRequest);
        } catch (Unauthorized) {
            return new Response('', 401);
        }

        return $this->converter->toHttpFoundationResponse($this->receiver->handle($psrRequest));
    }
}
