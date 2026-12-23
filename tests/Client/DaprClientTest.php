<?php

declare(strict_types=1);

namespace Dapr\Tests\Client;

use Dapr\Client\DaprClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class DaprClientTest extends TestCase
{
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
