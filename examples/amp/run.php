<?php

declare(strict_types=1);


require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/concurrency/runner.php';

\Dapr\Examples\Concurrency\runHostSuite(
    __DIR__ . '/cases.php',
    'amp ' . (string) \Composer\InstalledVersions::getPrettyVersion('amphp/amp'),
    $argv,
);
