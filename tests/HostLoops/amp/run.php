<?php

declare(strict_types=1);


require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/common/runner.php';

\Dapr\Tests\HostLoops\runHostSuite(
    __DIR__ . '/cases.php',
    'amp ' . (string) \Composer\InstalledVersions::getPrettyVersion('amphp/amp'),
    $argv,
);
