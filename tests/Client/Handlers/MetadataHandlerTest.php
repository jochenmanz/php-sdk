<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\MetadataResponse;
use Dapr\Client\RegisteredActor;
use Dapr\Client\RegisteredComponent;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class MetadataHandlerTest extends TestCase
{
    public function testMetadataIsReadAlsoWithoutTheZeroValuesThatDaprOmits(): void
    {
        $answer = '{"id":"my-app","actors":[{"type":"Cart","count":2},{"type":"Idle"}],"extended":{"key":"value"},'
            . '"components":[{"name":"store","type":"state.redis","version":"v1"},{"name":"echo","type":"conversation.echo"}]}';

        self::assertEquals(
            new MetadataResponse(
                id: 'my-app',
                actors: [new RegisteredActor('Cart', 2), new RegisteredActor('Idle', 0)],
                extended: ['key' => 'value'],
                components: [new RegisteredComponent('store', 'state.redis', 'v1'), new RegisteredComponent('echo', 'conversation.echo', '')],
            ),
            DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->metadata->get(),
        );
    }
}
