<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal;

use Dapr\Grpc\Internal\Endpoint;
use Dapr\Tests\Grpc\Internal\Http2\ConnectionTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class EndpointTest extends ConnectionTestCase
{
    #[DataProvider('endpoints')]
    public function testEndpointsHaveTheFormsOfEveryDaprSdk(string $endpoint, string $host, int $port, bool $tls): void
    {
        self::assertEquals(new Endpoint($host, $port, $tls), Endpoint::parse($endpoint));
    }

    /** @return iterable<array{string, string, int, bool}> */
    public static function endpoints(): iterable
    {
        yield ['localhost:50001', 'localhost', 50001, false];
        yield ['http://localhost:50001', 'localhost', 50001, false];
        yield ['http://dapr.example.com', 'dapr.example.com', 443, false];
        yield ['HtTpS://dapr.example.com', 'dapr.example.com', 443, true];
        yield ['grpcs://sidecar:50001', 'sidecar', 50001, true];
        yield ['https://dapr.example.com', 'dapr.example.com', 443, true];
        yield ['https://dapr.example.com:8443', 'dapr.example.com', 8443, true];
        yield ['dns:sidecar:50001', 'sidecar', 50001, false];
        yield ['dns://1.1.1.1/sidecar:50001', 'sidecar', 50001, false];
        yield ['sidecar:443?tls=true', 'sidecar', 443, true];
        yield ['[::1]:50001', '[::1]', 50001, false];
    }

    public function testAnEndpointWithoutAHostIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Endpoint::parse('');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['unknown://host:50001'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['host:0'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['host:50001?tls=maybe'])]
    public function testInvalidEndpointsFailClosed(string $address): void
    {
        $this->expectException(InvalidArgumentException::class);
        Endpoint::parse($address);
    }
}
