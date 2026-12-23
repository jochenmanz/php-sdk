<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use Dapr\Exceptions\CacheFailure;

class FileWriter
{
    public static function write(string $filename, string $contents): void
    {
        if (!is_dir(dirname($filename))) {
            mkdir(dirname($filename), recursive: true);
        }
        $directory = dirname($filename);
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
