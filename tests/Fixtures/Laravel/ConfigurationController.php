<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfigurationController
{
    public function __construct(
        private ConfigurationReceiver $receiver,
        private HttpFoundationPsr7Converter $converter,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $this->converter->toHttpFoundationResponse(
            $this->receiver->handle($this->converter->toPsrRequest($request)),
        );
    }
}
