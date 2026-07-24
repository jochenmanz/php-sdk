<?php

declare(strict_types=1);

namespace Dapr;

use InvalidArgumentException;
use Psr\Log\LogLevel;

/**
 * Typed configuration for app runtime toggles.
 */
class AppConfiguration
{
    /**
     * @throws InvalidArgumentException If validation fails
     */
    public function __construct(
        public readonly string $port = '3500',
        public readonly string $logLevel = LogLevel::WARNING,
    ) {
        $this->validate();
    }

    private function validate(): void
    {
        if (!is_numeric($this->port) || (int) $this->port < 1 || (int) $this->port > 65535) {
            throw new InvalidArgumentException("Port must be a valid port number (1-65535), got '{$this->port}'");
        }

        $validLevels = [
            LogLevel::DEBUG,
            LogLevel::INFO,
            LogLevel::NOTICE,
            LogLevel::WARNING,
            LogLevel::ERROR,
            LogLevel::CRITICAL,
            LogLevel::ALERT,
            LogLevel::EMERGENCY,
        ];

        if (!in_array($this->logLevel, $validLevels, true)) {
            throw new InvalidArgumentException(
                "Invalid log level '{$this->logLevel}'. Must be one of: " . implode(', ', $validLevels),
            );
        }
    }
}
