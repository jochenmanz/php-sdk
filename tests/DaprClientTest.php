<?php

use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use PHPUnit\Framework\TestCase;

class DaprClientTest extends TestCase
{
    public function testDaprClientComposesAllHandlers(): void
    {
        $state = $this->createMock(StateHandler::class);
        $actor = $this->createMock(ActorHandler::class);
        $pubsub = $this->createMock(PubSubHandler::class);
        $secret = $this->createMock(SecretsHandler::class);
        $binding = $this->createMock(BindingHandler::class);
        $invoke = $this->createMock(InvokeHandler::class);
        $sidecar = $this->createMock(SidecarHandler::class);
        $workflow = $this->createMock(WorkflowHandler::class);
        $configuration = $this->createMock(ConfigurationHandler::class);
        $lock = $this->createMock(LockHandler::class);
        $metadata = $this->createMock(MetadataHandler::class);
        $promiseHandler = $this->createMock(PromiseHandler::class);

        $client = new DaprClient(
            state: $state,
            actor: $actor,
            pubsub: $pubsub,
            secret: $secret,
            binding: $binding,
            invoke: $invoke,
            sidecar: $sidecar,
            workflow: $workflow,
            configuration: $configuration,
            lock: $lock,
            metadata: $metadata,
            promiseHandler: $promiseHandler,
        );

        $this->assertSame($state, $client->state);
        $this->assertSame($actor, $client->actor);
        $this->assertSame($pubsub, $client->pubsub);
        $this->assertSame($secret, $client->secret);
        $this->assertSame($binding, $client->binding);
        $this->assertSame($invoke, $client->invoke);
        $this->assertSame($sidecar, $client->sidecar);
        $this->assertSame($workflow, $client->workflow);
        $this->assertSame($configuration, $client->configuration);
        $this->assertSame($lock, $client->lock);
        $this->assertSame($metadata, $client->metadata);
        $this->assertSame($promiseHandler, $client->promiseHandler);
    }
}
