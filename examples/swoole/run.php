<?php

declare(strict_types=1);

/**
 * Runs every Swoole host check case against the shared fixture server.
 *
 *   php examples/swoole/run.php [--only=case,case] [--json=results.json]
 */

require dirname(__DIR__) . '/concurrency/runner.php';

\Dapr\Examples\Concurrency\runHostSuite(
    __DIR__ . '/cases.php',
    'swoole ' . (phpversion('swoole') ?: 'not loaded'),
    $argv,
);
