<?php

use Dapr\Client\Handlers\SecretsHandler;
use Dapr\exceptions\DaprException;
use DI\DependencyException;
use DI\NotFoundException;

require_once __DIR__ . '/DaprTests.php';

/**
 * Class SecretTest
 */
class SecretTest extends DaprTests
{
    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws DaprException
     */
    public function testRetrieveSecret()
    {
        $container = $this->getHttpClientStack(
            [
                new \GuzzleHttp\Psr7\Response(200, body: json_encode(['secret' => 'my_secret']))
            ]
        );
        $handler = $this->getNewSecretsHandler($container->client);
        $secret = $handler->getSecret('store', 'test', ['meta' => 'data']);
        $this->assertSame(['secret' => 'my_secret'], $secret);

        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/test', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }

    /**
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException
     */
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
        $secrets = $handler->getBulkSecret('store', ['meta' => 'data']);
        $this->assertSame(['secret1' => ['key1' => 'value1'], 'secret2' => ['key2' => 'value2']], $secrets);
        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/bulk', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }

    /**
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException
     */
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
        $secret = $handler->getSecret('store', 'test', ['meta' => 'data']);
        $this->assertNull($secret);
        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.meta=data', $request);
        $this->assertRequestUri('/v1.0/secrets/store/test', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestBody('', $request);
    }
}
