<?php

declare(strict_types=1);

namespace Dapr\State;

/**
 * Class FileWriter
 * @package Dapr\State
 */
class FileWriter
{
    /**
     * @param string $filename The filename to write to
     * @param string $contents The contents of the file to write
     *
     * @return void
     */
    public static function write(string $filename, string $contents): void
    {
        if (!is_dir(dirname($filename))) {
            mkdir(dirname($filename), recursive: true);
        }
        $handle = fopen($filename, 'w');
        if (!$handle) {
            throw new \RuntimeException('Unable to open ' . $filename . ' for writing!');
        }
        $contentLength = strlen($contents);
        $writeResult = fwrite($handle, $contents, $contentLength);
        if ($writeResult !== $contentLength) {
            throw new \RuntimeException('Failed to write all content to ' . $filename);
        }
        if (!fflush($handle)) {
            throw new \RuntimeException('Failed to flush ' . $filename . ' to disk.');
        }
        $closeResult = fclose($handle);
        unset($handle);
        if (!$closeResult) {
            throw new \RuntimeException('Failed to close ' . $filename);
        }
    }
}
