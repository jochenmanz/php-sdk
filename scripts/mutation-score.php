<?php

declare(strict_types=1);

/*
 * Measures the mutation score of each area, which is a folder of `src/`, and compares it with the recorded baseline in
 * scripts/mutation-baseline.json. Fails if a score is more than two points below it.
 *
 *     composer mutation                    # all areas, three to four hours with two processes
 *     composer mutation -- State Workflow  # some areas
 *     composer mutation -- -j2             # options go to Infection
 *     composer mutation -- --record        # also writes the results to the baseline
 *
 * The score is the share of mutants that the unit tests detect. Code without a test counts as not detected.
 * Mutants that Infection skips do not count.
 * The mutants that survived are in var/infection/<area>.txt.
 */

const BASELINE = __DIR__ . '/mutation-baseline.json';
const COVERAGE = 'var/infection/coverage';
const TEMPORARY = 'var/infection/tmp';
const TOLERANCE = 2.0;

/** Runs a command with its output on the terminal and stops the script if it fails. */
function run(array $command): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
    if ($process === false || proc_close($process) !== 0) {
        fwrite(STDERR, 'Failed: ' . implode(' ', $command) . "\n");
        exit(1);
    }
}

chdir(dirname(__DIR__));
$arguments = array_slice($argv, 1);
$record = in_array('--record', $arguments, true);
$options = array_filter($arguments, static fn(string $argument): bool =>
    str_starts_with($argument, '-') && $argument !== '--record');
$known = array_map(basename(...), glob('src/*', GLOB_ONLYDIR));
$areas = array_values(array_filter($arguments, static fn(string $argument): bool => !str_starts_with($argument, '-')));
if (($unknown = array_diff($areas, $known)) !== []) {
    fwrite(STDERR, 'No such folder in src/: ' . implode(', ', $unknown) . "\n");
    exit(1);
}

$baseline = is_file(BASELINE) ? json_decode(file_get_contents(BASELINE), true, flags: JSON_THROW_ON_ERROR) : [];

// Mutants that hang are killed and leave their temporary files behind.
run(['rm', '-rf', TEMPORARY]);
mkdir(TEMPORARY, 0o700, true);
putenv('TMPDIR=' . getcwd() . '/' . TEMPORARY);

// All areas use the coverage of one run of the unit tests. Infection stops if it is missing.
array_map(unlink(...), glob(COVERAGE . '/{junit.xml,coverage-xml/index.xml}', GLOB_BRACE));
putenv('XDEBUG_MODE=coverage'); // for those who have Xdebug instead of PCOV
run([PHP_BINARY, '-d', 'pcov.enabled=1', '-d', 'pcov.directory=.', 'vendor/bin/phpunit', '--no-progress',
    '--coverage-xml=' . COVERAGE . '/coverage-xml', '--log-junit=' . COVERAGE . '/junit.xml']);

$table = sprintf("\n%-15s %8s %9s %7s %9s\n", 'Area', 'Mutants', 'Survived', 'Score', 'Baseline');
$worse = [];
foreach ($areas ?: $known as $area) {
    $summary = "var/infection/$area.json";
    if (is_file($summary)) {
        unlink($summary);
    }

    run([PHP_BINARY, 'vendor/bin/infection', "src/$area/", '--coverage=' . COVERAGE, '--skip-initial-tests',
        '--only-covering-test-cases', '--with-uncovered', '--no-progress', '--show-mutations=0',
        "--logger-summary-json=$summary", "--logger-text=var/infection/$area.txt", ...$options]);
    $stats = json_decode(file_get_contents($summary), true, flags: JSON_THROW_ON_ERROR)['stats'];
    $before = $baseline[$area]['score'] ?? null;
    if ($before !== null && $stats['msi'] < ($before - TOLERANCE)) {
        $worse[] = $area;
    }

    $result = [
        'mutants' => $stats['totalMutantsCount'],
        'survived' => $stats['escapedCount'] + $stats['notCoveredCount'],
        'score' => $stats['msi'],
    ];
    $table .= sprintf("%-15s %8d %9d %7.2f %9s\n", $area, ...[...array_values($result), $before ?? '-']);
    if ($record) {
        $baseline[$area] = $result;
        ksort($baseline);
        file_put_contents(BASELINE, json_encode($baseline, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }
}

echo $table;
if ($worse !== [] && !$record) {
    fwrite(STDERR, sprintf("\nMore than %d points below the baseline: %s\n", TOLERANCE, implode(', ', $worse)));
    exit(1);
}
