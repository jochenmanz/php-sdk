<?php

declare(strict_types=1);

namespace Dapr;

/**
 * Typed configuration for app runtime toggles.
 */
class AppConfiguration
{
    public function __construct(
        public readonly string $port = '3500',
        public readonly string $logLevel = \Psr\Log\LogLevel::WARNING,
    ) {}
}
