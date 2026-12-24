<?php

declare(strict_types=1);

/*
 * Runs the unit tests in several PHPUnit processes at the same time. Fails if a test fails, and also if PHPUnit does
 * not start or a test file did not run.
 *
 *     composer test:parallel                     # two processes
 *     composer test:parallel -- -j4              # four processes
 *     composer test:parallel -- tests/Workflow   # some folders or files
 */

const BATCHES_PER_PROCESS = 4;
const PHPUNIT = [PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.xml', '--colors=never'];

function fail(string $message): never
{
    fwrite(STDERR, "$message\n");
    exit(1);
}

/** @return array{resource, string} the process, and the file with all it prints */
function start(array $arguments): array
{
    $output = tempnam(sys_get_temp_dir(), 'dapr-parallel-');
    $process = proc_open([...PHPUNIT, ...$arguments], [['null'], ['file', $output, 'w'], ['redirect', 1]], $pipes);

    return $process === false ? fail('Cannot start PHPUnit') : [$process, $output];
}

function contentsOf(string $file): string
{
    $contents = file_get_contents($file);
    unlink($file);

    return $contents;
}

/** @return array<string, int> how many tests ran, per file */
function countTests(string $log): array
{
    $xml = $log === '' ? false : simplexml_load_string($log);
    $files = $xml === false ? [] : array_map(strval(...), $xml->xpath('//testcase/@file'));

    return array_count_values($files);
}

chdir(dirname(__DIR__));
$processes = 2;
$paths = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^-j([1-9]\d*)$/', $argument, $match) === 1) {
        $processes = (int) $match[1];
    } elseif (str_starts_with($argument, '-')) {
        fail("Unknown option $argument. Use composer test for the options of PHPUnit.");
    } else {
        $paths[] = $argument;
    }
}

$started = microtime(true);
[$listing, $output] = start(['--list-test-files', ...$paths]);
$exitCode = proc_close($listing);
$list = contentsOf($output);
preg_match_all('/^ - (.+)$/m', $list, $matches);
$files = $matches[1];
if ($exitCode !== 0 || $files === []) {
    fail("$list\nPHPUnit did not start or found no tests.");
}

// Neighbours go to different batches, because slow files are often in the same folder.
$batches = [];
foreach ($files as $index => $file) {
    $batches[$index % ($processes * BATCHES_PER_PROCESS)][] = $file;
}

$running = [];
$tests = [];
$failed = false;
while ($batches !== [] || $running !== []) {
    while ($batches !== [] && count($running) < $processes) {
        $log = tempnam(sys_get_temp_dir(), 'dapr-parallel-');
        $running[] = [...start(['--no-progress', '--log-junit', $log, ...array_shift($batches)]), $log];
    }

    foreach ($running as $key => [$process, $output, $log]) {
        $status = proc_get_status($process);
        if ($status['running']) {
            continue;
        }

        unset($running[$key]);
        $printed = contentsOf($output);
        $tests += countTests(contentsOf($log));
        // Warnings and deprecations leave the exit code at 0. Show them too.
        $passed = $status['exitcode'] === 0;
        if (!$passed || preg_match('/^OK \(/m', $printed) !== 1) {
            echo $printed, "\n";
        }

        $failed = $failed || !$passed;
    }

    usleep(20_000);
}

$notRun = array_diff($files, array_keys($tests));
if ($notRun !== []) {
    fail("FAILED: no test ran in\n" . implode("\n", $notRun));
}

$summary = sprintf('%d tests in %d files, %.1f s', array_sum($tests), count($files), microtime(true) - $started);
if ($failed) {
    fail("FAILED: $summary. See the output above.");
}

echo "OK: $summary, up to $processes processes\n";
