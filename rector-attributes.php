<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSets([
        __DIR__ . '/vendor/rector/rector/config/set/behat-annotations-to-attributes.php',
        __DIR__ . '/vendor/rector/rector/vendor/rector/rector-phpunit/config/sets/annotations-to-attributes.php',
        __DIR__ . '/vendor/rector/rector/vendor/rector/rector-symfony/config/sets/symfony/annotations-to-attributes.php',
        __DIR__ . '/vendor/rector/rector/vendor/rector/rector-symfony/config/sets/jms/annotations-to-attributes.php',
        __DIR__ . '/vendor/rector/rector/vendor/rector/rector-symfony/config/sets/symfony/symfony5/symfony52-validator-attributes.php',
    ]);
