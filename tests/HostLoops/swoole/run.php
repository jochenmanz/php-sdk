<?php

declare(strict_types=1);


require dirname(__DIR__) . '/common/runner.php';

\Dapr\Tests\HostLoops\runHostSuite(
    __DIR__ . '/cases.php',
    'swoole ' . (phpversion('swoole') ?: 'not loaded'),
    $argv,
);
