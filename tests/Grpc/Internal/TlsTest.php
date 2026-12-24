<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal;

use Dapr\Tests\Mocks\TlsServer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Every call carries the API token, so it may go only to a server that proves who it is.
 */
final class TlsTest extends TestCase
{
    /** Which certificates PHP trusts can be set only when it starts. */
    private const string CLIENT = <<<'PHP'
        require $argv[1];
        try {
            Dapr\Client\DaprClient::create(
                new Dapr\Client\SidecarConfig(apiToken: 'secret', grpcEndpoint: "https://localhost:{$argv[2]}"),
                timeout: 5.0,
            )->jobs->list();
        } catch (Dapr\Exceptions\DaprException $failure) {
            echo $failure->getMessage();
        }
        PHP;

    #[TestWith(['localhost', true, 'PRI * HTTP/2.0'], 'trusted')]
    #[TestWith(['localhost', false, ''], 'unknown issuer')]
    #[TestWith(['other.example', true, ''], 'certificate of another host')]
    public function testACallGoesOnlyToAServerWithATrustedCertificateForItsHost(string $host, bool $isTrusted, string $received): void
    {
        $server = TlsServer::start($host);
        $trust = $isTrusted ? ['-d', "openssl.cafile={$server->certificate}"] : [];
        $process = proc_open(
            [PHP_BINARY, ...$trust, '-r', self::CLIENT, dirname(__DIR__, 3) . '/vendor/autoload.php', (string) $server->port],
            [['null'], ['pipe', 'w'], ['null']],
            $pipes,
        );
        self::assertIsResource($process);
        $message = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertSame($received, $server->received(), $message);
        if ($received === '') {
            self::assertStringContainsString('TLS handshake', $message);
        }
    }
}
