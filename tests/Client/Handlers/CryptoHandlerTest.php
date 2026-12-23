<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\CryptoHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class CryptoHandlerTest extends TestCase
{
    private array $history = [];

    private function createHandler(array $responses): CryptoHandler
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);

        return new CryptoHandler(new \Dapr\Client\Transport\GuzzleTransport($client));
    }

    public function testEncrypt(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'encrypted-binary-data')]);
        $result = $handler->encrypt('my-vault', 'my-key', 'hello world', 'RSA');

        $this->assertSame('encrypted-binary-data', $result);
        $request = $this->history[0]['request'];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/v1.0-alpha1/crypto/my-vault/encrypt', $request->getUri()->getPath());
        self::assertSame('hello world', (string) $request->getBody());
        self::assertSame('my-key', $request->getHeaderLine('dapr-key-name'));
        self::assertSame('RSA', $request->getHeaderLine('dapr-key-wrap-algorithm'));
        self::assertSame('application/octet-stream', $request->getHeaderLine('Content-Type'));
    }

    public function testEncryptWithCipher(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'encrypted')]);
        $result = $handler->encrypt('my-vault', 'my-key', 'hello', 'AES', cipher: 'aes-gcm', decryptionKeyName: 'other-key');

        $this->assertSame('encrypted', $result);
        self::assertSame('aes-gcm', $this->history[0]['request']->getHeaderLine('dapr-data-encryption-cipher'));
        self::assertSame('other-key', $this->history[0]['request']->getHeaderLine('dapr-decryption-key-name'));
    }

    public function testDecrypt(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'hello world')]);
        $result = $handler->decrypt('my-vault', 'my-key', 'encrypted-data');

        $this->assertSame('hello world', $result);
        $request = $this->history[0]['request'];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/v1.0-alpha1/crypto/my-vault/decrypt', $request->getUri()->getPath());
        self::assertSame('encrypted-data', (string) $request->getBody());
        self::assertSame('my-key', $request->getHeaderLine('dapr-key-name'));
        self::assertSame('application/octet-stream', $request->getHeaderLine('Content-Type'));
    }

    public function testOmittingDecryptionKeyTakesPrecedenceOverItsName(): void
    {
        $handler = $this->createHandler([new Response(200, [], 'sealed')]);
        self::assertSame('sealed', $handler->encrypt('vault', 'key', 'plain', 'RSA', decryptionKeyName: 'other', omitDecryptionKeyName: true));
        $request = $this->history[0]['request'];
        self::assertSame('true', $request->getHeaderLine('dapr-omit-decryption-key-name'));
        self::assertFalse($request->hasHeader('dapr-decryption-key-name'));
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
