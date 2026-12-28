<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\DaprClient;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;

abstract class AppHandlerTestCase extends CallbackTestCase
{
    protected ?MockTransport $sidecar = null;

    /** The client that the app handler shares with the rest of the app. */
    protected DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        CallbackActor::$log = [];
        CallbackActor::$onRemind = null;
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     * @param list<Response> $sidecar
     */
    protected function handler(?callable $configure = null, array $sidecar = []): DaprAppHandler
    {
        $this->sidecar = new MockTransport($sidecar);
        $this->client = DaprClient::over($this->sidecar);
        $builder = new DaprAppBuilder()
            ->actors(new ActorConfig(['CallbackActor' => CallbackActor::class], keepActive: true))
            ->daprClient($this->client)
            ->logger($this->logger);
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }
}
