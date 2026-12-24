<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class SecretsHandlerTest extends TestCase
{
    public function testSecretsAreReadOneByOneOrTogether(): void
    {
        $transport = new MockTransport([
            new Response(200, [], '{"key":"value"}'),
            new Response(204),
            new Response(200, [], '{"a":null,"b":{"b":"1"}}'), // Go encodes an empty map that was never filled as `null`
        ]);
        $secrets = DaprClient::over($transport)->secret;

        self::assertSame(['key' => 'value'], $secrets->get('store', 'key'));
        self::assertNull($secrets->get('store', 'missing'));
        self::assertSame(['a' => [], 'b' => ['b' => '1']], $secrets->getBulk('store', ['zone' => 'w']));
        self::assertSame('/v1.0/secrets/store/bulk?metadata.zone=w', (string) $transport->lastRequest()?->getUri());
    }
}
