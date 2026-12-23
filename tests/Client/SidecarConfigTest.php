<?php

declare(strict_types=1);

namespace Dapr\Tests\Client;

use Dapr\Client\SidecarConfig;
use PHPUnit\Framework\TestCase;

class SidecarConfigTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    public function testDefaultsMatchTheDaprCli(): void
    {
        self::assertEquals(new SidecarConfig(), SidecarConfig::fromEnvironment());
    }

    public function testPortsAndTokenComeFromTheEnvironment(): void
    {
        putenv('DAPR_HTTP_PORT=3601');
        putenv('DAPR_API_TOKEN=secret');

        self::assertEquals(
            new SidecarConfig('http://localhost:3601', 'secret'),
            SidecarConfig::fromEnvironment(),
        );
    }

    public function testEndpointsWinOverPorts(): void
    {
        putenv('DAPR_HTTP_PORT=3601');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com:8443/');

        $config = SidecarConfig::fromEnvironment();

        self::assertSame('https://dapr.example.com:8443', $config->httpEndpoint);
    }

    /** A framework's `.env` loader may fill only `$_SERVER` and `$_ENV`. */
    public function testVariablesThatOnlyPhpKnowsCountToo(): void
    {
        $_SERVER['DAPR_HTTP_PORT'] = '3601';
        $_ENV['DAPR_API_TOKEN'] = 'from-env';

        self::assertEquals(new SidecarConfig('http://localhost:3601', 'from-env'), SidecarConfig::fromEnvironment());
    }

    public function testTheProcessEnvironmentWinsAndEmptyValuesDoNotCount(): void
    {
        putenv('DAPR_API_TOKEN=process');
        $_SERVER['DAPR_API_TOKEN'] = 'server';
        putenv('DAPR_HTTP_PORT=');
        $_SERVER['DAPR_HTTP_PORT'] = '';
        $_ENV['DAPR_HTTP_PORT'] = '3602';
        $_SERVER['DAPR_HTTP_ENDPOINT'] = 'http://server:1';
        $_ENV['DAPR_HTTP_ENDPOINT'] = 'http://env:1';

        self::assertEquals(new SidecarConfig('http://server:1', 'process'), SidecarConfig::fromEnvironment());
        unset($_SERVER['DAPR_HTTP_ENDPOINT'], $_ENV['DAPR_HTTP_ENDPOINT']);
        self::assertSame('http://localhost:3602', SidecarConfig::fromEnvironment()->httpEndpoint);
    }
}
