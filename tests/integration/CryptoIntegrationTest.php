<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

/**
 * Data that the sidecar encrypts with a key that this app never sees.
 */
class CryptoIntegrationTest extends TestCase
{
    public function testDataAndStreamsAreEncryptedAndDecrypted(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $text = "secret \0 " . str_repeat('ü', 100_000); // more than one segment of 64 KiB

        $sealed = $client->crypto->encrypt('crypto', 'test-key', $text, keyWrapAlgorithm: 'A256KW');
        self::assertStringNotContainsString('secret', $sealed);
        self::assertSame($text, $client->crypto->decrypt('crypto', 'test-key', $sealed));

        $stream = $client->crypto->encryptStream('crypto', 'test-key', Utils::streamFor($text), keyWrapAlgorithm: 'A256KW');
        self::assertSame($text, (string) $client->crypto->decryptStream('crypto', 'test-key', Utils::streamFor((string) $stream)));
    }
}
