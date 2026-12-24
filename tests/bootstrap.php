<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

/*
 * Gives each test process its own temporary directory. Processes would otherwise share the generated actor proxies, and
 * a test could load a class that a mutant of the generator wrote.
 *
 * PHP reads TMPDIR only when it needs the directory for the first time. The Swoole extension needs it while PHP starts: the
 * tests then use the shared directory, which is harmless without mutants. Do not run the mutation tests with Swoole.
 */
(static function (): void {
    $process = getmypid();
    $previous = getenv('TMPDIR');
    $directory = ($previous ?: '/tmp') . '/dapr-tests-' . bin2hex(random_bytes(6));
    mkdir($directory, 0o700) || throw new RuntimeException("Cannot create {$directory}");
    putenv("TMPDIR={$directory}");
    if (sys_get_temp_dir() !== $directory) {
        rmdir($directory);
        putenv($previous === false ? 'TMPDIR' : "TMPDIR={$previous}");

        return;
    }

    register_shutdown_function(static function () use ($process, $directory): void {
        // Not in a child process that a test has forked
        if (getmypid() === $process) {
            new Symfony\Component\Filesystem\Filesystem()->remove($directory);
        }
    });
})();
