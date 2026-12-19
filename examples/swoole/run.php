<?php

declare(strict_types=1);


require dirname(__DIR__) . '/concurrency/runner.php';

\Dapr\Examples\Concurrency\runHostSuite(
    __DIR__ . '/cases.php',
    'swoole ' . (phpversion('swoole') ?: 'not loaded'),
    $argv,
);
