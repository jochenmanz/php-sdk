<?php

declare(strict_types=1);

use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\PromiseHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class CryptoHandlerTest extends TestCase
{
    private function createHandler(array $responses): CryptoHandler
    {
        $mock = new MockHandler($responses);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $promiseHandler = new PromiseHandler();

        return new CryptoHandler($client, $promiseHandler);
    }

    public function testEncrypt(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'encrypted-binary-data')]);
        $result = $handler->encrypt('my-vault', 'my-key', 'hello world', 'RSA');

        $this->assertSame('encrypted-binary-data', $result);
    }

    public function testEncryptWithCipher(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'encrypted')]);
        $result = $handler->encrypt('my-vault', 'my-key', 'hello', 'AES', cipher: 'aes-gcm');

        $this->assertSame('encrypted', $result);
    }

    public function testDecrypt(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'hello world')]);
        $result = $handler->decrypt('my-vault', 'my-key', 'encrypted-data');

        $this->assertSame('hello world', $result);
    }
}
