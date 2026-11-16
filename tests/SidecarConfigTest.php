<?php

declare(strict_types=1);

use Dapr\Client\SidecarConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SidecarConfigTest extends TestCase
{
    private const array VARIABLES = ['DAPR_HTTP_ENDPOINT', 'DAPR_HTTP_PORT', 'DAPR_GRPC_ENDPOINT', 'DAPR_GRPC_PORT', 'DAPR_API_TOKEN'];

    #[\Override]
    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            putenv($name);
        }
    }

    public function testDefaultsMatchTheDaprCli(): void
    {
        self::assertEquals(new SidecarConfig(), SidecarConfig::fromEnvironment());
    }

    public function testPortsAndTokenComeFromTheEnvironment(): void
    {
        putenv('DAPR_HTTP_PORT=3601');
        putenv('DAPR_GRPC_PORT=50007');
        putenv('DAPR_API_TOKEN=secret');

        self::assertEquals(
            new SidecarConfig('http://localhost:3601', 'localhost', '50007', false, 'secret'),
            SidecarConfig::fromEnvironment(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function grpcEndpoints(): iterable
    {
        yield 'https' => ['https://dapr.example.com', 'dapr.example.com', '443', true];
        yield 'http with port' => ['http://10.0.0.5:50009', '10.0.0.5', '50009', false];
        yield 'bare host:port' => ['sidecar:50001', 'sidecar', '50001', false];
        yield 'bare port 443' => ['dapr.example.com:443', 'dapr.example.com', '443', true];
    }

    #[DataProvider('grpcEndpoints')]
    public function testEndpointsWinOverPorts(string $endpoint, string $host, string $port, bool $tls): void
    {
        putenv('DAPR_GRPC_PORT=50007');
        putenv("DAPR_GRPC_ENDPOINT={$endpoint}");
        putenv('DAPR_HTTP_PORT=3601');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com:8443/');

        $config = SidecarConfig::fromEnvironment();

        self::assertSame('https://dapr.example.com:8443', $config->httpEndpoint);
        self::assertSame([$host, $port, $tls], [$config->grpcHost, $config->grpcPort, $config->grpcTls]);
    }
}
