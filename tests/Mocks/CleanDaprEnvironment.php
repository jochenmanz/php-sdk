<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Runs each test without the `DAPR_*` variables of the shell, such as those `dapr run` sets, and puts them back. PHP
 * copies them into `$_SERVER`, so `putenv()` alone does not clear them.
 */
trait CleanDaprEnvironment
{
    /** @var array<string, array{string|false, mixed, mixed}> */
    private array $daprEnvironment = [];

    #[Before]
    protected function clearDaprEnvironment(): void
    {
        foreach (['DAPR_HTTP_ENDPOINT', 'DAPR_HTTP_PORT', 'DAPR_API_TOKEN', 'APP_API_TOKEN'] as $name) {
            $this->daprEnvironment[$name] = [getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

    #[After]
    protected function restoreDaprEnvironment(): void
    {
        foreach ($this->daprEnvironment as $name => [$process, $server, $env]) {
            putenv($process === false ? $name : "{$name}={$process}");
            unset($_SERVER[$name], $_ENV[$name]);
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
        }
    }
}
