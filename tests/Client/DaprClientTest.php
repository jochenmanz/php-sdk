<?php

namespace Dapr\Tests\Client;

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
    public function testDefaultContainerProvidesNewBuildingBlocksOnFacade(): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/../../examples/config.php');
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

        $this->assertSame('value', $client->state->get('store', 'key')->value);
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
