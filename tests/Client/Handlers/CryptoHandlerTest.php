<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

final class CryptoHandlerTest extends TestCase
{
    public function testBytesComeBackUnchanged(): void
    {
        $crypto = DaprClient::over(new MockTransport([new Response(200, [], "\x00\xFF"), new Response(200, [], "\xFE\x00")]))->crypto;

        self::assertSame("\x00\xFF", $crypto->encrypt('vault', 'key', 'plain', 'RSA'));
        self::assertSame("\xFE\x00", $crypto->decrypt('vault', 'key', 'sealed'));
    }

    public function testStreamsAreSentAndReturnedWithoutBuffering(): void
    {
        $transport = new MockTransport([new Response(200, [], 'sealed'), new Response(200, [], 'plain')]);
        $crypto = DaprClient::over($transport)->crypto;

        $sealed = $crypto->encryptStream('vault', 'key', Utils::streamFor('secret'), 'RSA', cipher: 'aes-gcm');
        $plain = $crypto->decryptStream('vault', 'key', $sealed);

        self::assertSame('plain', (string) $plain);
        self::assertSame([true, true], array_column(array_column($transport->history, 'options'), 'stream'));
        [$encrypt, $decrypt] = array_column($transport->history, 'request');
        self::assertSame(['secret', 'sealed'], [(string) $encrypt->getBody(), (string) $decrypt->getBody()]);
        self::assertSame(['RSA', 'aes-gcm'], [$encrypt->getHeaderLine('dapr-key-wrap-algorithm'), $encrypt->getHeaderLine('dapr-data-encryption-cipher')]);
        self::assertSame(['/v1.0-alpha1/crypto/vault/decrypt', 'key'], [$decrypt->getUri()->getPath(), $decrypt->getHeaderLine('dapr-key-name')]);
    }
}
