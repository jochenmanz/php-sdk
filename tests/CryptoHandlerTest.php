<?php

declare(strict_types=1);

use Dapr\Client\Handlers\CryptoHandler;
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

        return new CryptoHandler(new \Dapr\Client\Transport\GuzzleTransport($client));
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

    public function testStreamsAreSentAndReturnedWithoutBuffering(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'sealed-bytes'), new Response(200, [], 'plain')]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $handler = new CryptoHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client(['handler' => $stack])));

        $sealed = $handler->encryptStream('vault', 'key', \GuzzleHttp\Psr7\Utils::streamFor('secret'), 'RSA', cipher: 'aes-gcm');
        $plain = $handler->decryptStream('vault', 'key', $sealed);

        self::assertSame('plain', (string) $plain);
        self::assertSame('secret', (string) $history[0]['request']->getBody());
        self::assertSame('RSA', $history[0]['request']->getHeaderLine('dapr-key-wrap-algorithm'));
        self::assertSame('aes-gcm', $history[0]['request']->getHeaderLine('dapr-data-encryption-cipher'));
        self::assertTrue($history[0]['options']['stream']);
        self::assertSame('/v1.0-alpha1/crypto/vault/decrypt', $history[1]['request']->getUri()->getPath());
    }
}
