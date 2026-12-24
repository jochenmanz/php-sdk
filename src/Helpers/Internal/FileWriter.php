<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use Dapr\Exceptions\Internal\CacheFailure;

/**
 * Replaces a file at once, so that nobody reads a half-written one.
 *
 * @internal
 */
final class FileWriter
{
    private function __construct() {}

    /**
     * @throws CacheFailure when the file cannot be written
     */
    public static function write(string $filename, string $contents): void
    {
        $directory = dirname($filename);
        if (!is_dir($directory)) {
            mkdir($directory, recursive: true);
        }
        $temporary = tempnam($directory, '.dapr-');
        if ($temporary === false) {
            throw new CacheFailure('Unable to create a temporary file for ' . $filename);
        }
        try {
            if (
                dirname($temporary) !== realpath($directory)
                || file_put_contents($temporary, $contents) !== strlen($contents)
            ) {
                throw new CacheFailure('Failed to write all content to ' . $filename);
            }
            if (!rename($temporary, $filename)) {
                throw new CacheFailure('Failed to replace ' . $filename);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
