<?php

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Exceptions\DaprException;
use Dapr\Tests\DaprTests;
use DI\DependencyException;
use DI\NotFoundException;

class SecretsHandlerTest extends DaprTests
{
    public function testRetrieveSecret()
    {
        $container = $this->getHttpClientStack(
            [
                new \GuzzleHttp\Psr7\Response(200, body: json_encode(['secret' => 'my_secret']))
            ]
        );
        $handler = $this->getNewSecretsHandler($container->client);
        $secret = $handler->get('store', 'test', ['meta' => 'data']);
        $this->assertSame(['secret' => 'my_secret'], $secret);

        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/test', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }

    public function testGetAllSecrets()
    {
        $container = $this->getHttpClientStack(
            [
                new \GuzzleHttp\Psr7\Response(
                    200,
                    body: json_encode(['secret1' => ['key1' => 'value1'], 'secret2' => ['key2' => 'value2']])
                )
            ]
        );
        $handler = $this->getNewSecretsHandler($container->client);
        $secrets = $handler->getBulk('store', ['meta' => 'data']);
        $this->assertSame(['secret1' => ['key1' => 'value1'], 'secret2' => ['key2' => 'value2']], $secrets);
        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/bulk', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }

    public function testSecretNoExist()
    {
        $container = $this->getHttpClientStack(
            [
                new \GuzzleHttp\Psr7\Response(
                    204
                )
            ]
        );
        $handler = $this->getNewSecretsHandler($container->client);
        $secret = $handler->get('store', 'test', ['meta' => 'data']);
        $this->assertNull($secret);
        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/test', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }

    public function testASecretWithoutValuesIsEmpty(): void
    {
        $answers = [new \GuzzleHttp\Psr7\Response(200, body: '{"a":null,"b":{"b":"1"}}')];
        $handler = $this->getNewSecretsHandler($this->getHttpClientStack($answers)->client);

        self::assertSame(['a' => [], 'b' => ['b' => '1']], $handler->getBulk('store'));
    }

    public function testASecretThatIsNoStringIsRefused(): void
    {
        $answers = [new \GuzzleHttp\Psr7\Response(200, body: '{"key":{"nested":1}}')];
        $handler = $this->getNewSecretsHandler($this->getHttpClientStack($answers)->client);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $handler->get('store', 'key');
    }
}
