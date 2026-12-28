<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal;

use Dapr\Grpc\Internal\Endpoint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EndpointTest extends TestCase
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
        yield ['http://dapr.example.com', 'dapr.example.com', 443, false];
        yield ['grpcs://sidecar:50001', 'sidecar', 50001, true];
        yield ['https://dapr.example.com:8443', 'dapr.example.com', 8443, true];
        yield ['HTTPS://dapr.example.com:8443', 'dapr.example.com', 8443, true];
        yield ['dns:sidecar:50001', 'sidecar', 50001, false];
        yield ['dns://1.1.1.1/sidecar:50001', 'sidecar', 50001, false];
        yield ['sidecar:443?tls=true', 'sidecar', 443, true];
        yield ['[::1]:50001', '[::1]', 50001, false];
    }

    #[TestWith([''])]
    #[TestWith(['unknown://host:50001'])]
    #[TestWith(['host:0'])]
    #[TestWith(['host:50001?tls=maybe'])]
    public function testAnUnusableEndpointIsRefused(string $address): void
    {
        $this->expectException(InvalidArgumentException::class);
        Endpoint::parse($address);
    }
}
