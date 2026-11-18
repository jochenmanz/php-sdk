<?php

use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use DI\ContainerBuilder;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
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
        $jobs = $this->createMock(JobsHandler::class);
        $crypto = $this->createMock(CryptoHandler::class);
        $conversation = $this->createMock(ConversationHandler::class);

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
            jobs: $jobs,
            crypto: $crypto,
            conversation: $conversation,
            binaryStore: $this->createStub(\Dapr\Client\Handlers\BinaryStoreHandler::class),
            search: $this->createStub(\Dapr\Client\Handlers\SearchHandler::class),
            vector: $this->createStub(\Dapr\Client\Handlers\VectorHandler::class),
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
        $this->assertSame($jobs, $client->jobs);
        $this->assertSame($crypto, $client->crypto);
        $this->assertSame($conversation, $client->conversation);
    }

    public function testDefaultContainerProvidesNewBuildingBlocksOnFacade(): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/../examples/config.php');
        $client = $builder->build()->get(DaprClient::class);

        $this->assertInstanceOf(JobsHandler::class, $client->jobs);
        $this->assertInstanceOf(CryptoHandler::class, $client->crypto);
        $this->assertInstanceOf(ConversationHandler::class, $client->conversation);
        $this->assertInstanceOf(\Dapr\Client\Handlers\BinaryStoreHandler::class, $client->binaryStore);
        $this->assertInstanceOf(\Dapr\Client\Handlers\SearchHandler::class, $client->search);
        $this->assertInstanceOf(\Dapr\Client\Handlers\VectorHandler::class, $client->vector);
    }

    public function testCreateBuildsEveryBuildingBlockOnOneHttpClient(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '"value"'),
            new Response(204),
        ]));
        $stack->push(Middleware::history($history));
        $context = new \Dapr\Client\ReentrancyTokenContext();

        $client = DaprClient::create(new Client(['handler' => $stack]), reentrancyTokenContext: $context);

        $this->assertSame('value', $client->state->get('store', 'key'));
        $client->pubsub->publish('pubsub', 'topic', ['a' => 1]);
        $this->assertSame('/v1.0/state/store/key', $history[0]['request']->getUri()->getPath());
        $this->assertSame('/v1.0/publish/pubsub/topic', $history[1]['request']->getUri()->getPath());
        $this->assertSame($context, $client->actor->getReentrancyTokenContext());
        $this->assertNotNull($client->jobs);
        $this->assertNotNull($client->crypto);
        $this->assertNotNull($client->conversation);
    }

    public function testCreateGivesTheActorHandlerAReentrancyContextByDefault(): void
    {
        $this->assertNotNull(DaprClient::create(new Client())->actor->getReentrancyTokenContext());
    }

    public function testSettingsThatCannotApplyAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('configure the default HTTP client');
        DaprClient::create(httpClient: new \GuzzleHttp\Client(), retries: 3);
    }
}
