<?php

declare(strict_types=1);

use Dapr\Client\SidecarConfig;
use PHPUnit\Framework\TestCase;

class SidecarConfigTest extends TestCase
{
    private const array VARIABLES = ['DAPR_HTTP_ENDPOINT', 'DAPR_HTTP_PORT', 'DAPR_API_TOKEN'];

    #[\Override]
    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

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

        self::assertEquals(new SidecarConfig('http://localhost:3602', 'process'), SidecarConfig::fromEnvironment());
    }
}
