<?php

declare(strict_types=1);

namespace Dapr\Tests\Client;

use Dapr\Tests\Mocks\MockTransport;
use Dapr\Client\DaprClient;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class DaprClientTest extends TestCase
{
    public function testCreateBuildsEveryBuildingBlockOnOneTransport(): void
    {
        $history = [];
        $transport = new MockTransport([
            new Response(200, [], '"value"'),
            new Response(204),
        ]);
        $history = &$transport->history;
        $context = new \Dapr\Client\Internal\ReentrancyTokenContext();

        $client = DaprClient::create(transport: $transport, reentrancyTokenContext: $context);

        $this->assertSame('value', $client->state->get('store', 'key')->value);
        $client->pubsub->publish('pubsub', 'topic', ['a' => 1]);
        $this->assertSame('/v1.0/state/store/key', $history[0]['request']->getUri()->getPath());
        $this->assertSame('/v1.0/publish/pubsub/topic', $history[1]['request']->getUri()->getPath());
        $this->assertSame($context, $client->actor->getReentrancyTokenContext());
    }

    public function testCreateGivesTheActorHandlerAReentrancyContextByDefault(): void
    {
        $this->assertNotNull(DaprClient::create()->actor->getReentrancyTokenContext());
    }

    public function testSettingsThatCannotApplyAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('configure the default transport');
        DaprClient::create(transport: new MockTransport(), retries: 3);
    }
}
