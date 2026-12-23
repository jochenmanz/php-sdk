<?php

declare(strict_types=1);


require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/common/runner.php';

\Dapr\Tests\HostLoops\runHostSuite(
    __DIR__ . '/cases.php',
    sprintf(
        'react/event-loop %s, react/async %s',
        (string) \Composer\InstalledVersions::getPrettyVersion('react/event-loop'),
        (string) \Composer\InstalledVersions::getPrettyVersion('react/async'),
    ),
    $argv,
);
