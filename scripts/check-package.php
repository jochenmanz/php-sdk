<?php

declare(strict_types=1);

/*
 * Checks what a user gets from `composer require dapr/php-sdk`: builds the archive of the last commit, checks its files,
 * and installs it into empty projects: once alone, and once per bridge with only the optional packages of that bridge.
 *
 *     php scripts/check-package.php                 # newest allowed versions
 *     php scripts/check-package.php --prefer-lowest # lowest allowed versions
 */

/** Everything the archive may contain. Development files belong into .gitattributes as `export-ignore`. */
const SHIPPED = '~^(src/.+|docs/[a-z-]+\.md|resources/boost/skills/dapr-php-sdk/SKILL\.md'
    . '|(CHANGELOG|GLOSSARY|UPGRADE-2\.0|readme)\.md|LICENSE|composer\.json)$~';

const REQUIRED_FILES = [
    'src/Client/DaprClient.php',
    'resources/boost/skills/dapr-php-sdk/SKILL.md',
    'CHANGELOG.md',
    'GLOSSARY.md',
    'LICENSE',
    'UPGRADE-2.0.md',
    'composer.json',
    'readme.md',
];

$symfony = [
    'symfony/config',
    'symfony/console',
    'symfony/dependency-injection',
    'symfony/http-foundation',
    'symfony/http-kernel',
    'symfony/routing',
];
$laravel = [
    'illuminate/config',
    'illuminate/console',
    'illuminate/contracts',
    'illuminate/http',
    'illuminate/routing',
    'illuminate/support',
    'symfony/http-foundation',
];

/** Each project: the optional packages, the parts of `src/` that must work with them, and a script to run. */
$projects = [
    'core' => [[], ['.', 'Bridge/Internal', 'Bridge/Swoole'], 'smoke.php'],
    'amp' => [['amphp/amp'], ['Bridge/Amp'], null],
    'react' => [['react/async', 'react/event-loop'], ['Bridge/React'], null],
    'php-di' => [['php-di/php-di', 'psr/container'], ['Bridge/PhpDi'], null],
    'psr11' => [['psr/container'], ['Bridge/Psr11'], null],
    'http-foundation' => [['symfony/http-foundation'], ['Bridge/HttpFoundation'], null],
    'symfony' => [$symfony, ['Bridge/Symfony'], 'symfony.php'],
    'symfony-cache' => [['psr/cache'], ['Bridge/Symfony/Cache'], null],
    'symfony-lock' => [['symfony/lock'], ['Bridge/Symfony/Lock'], null],
    'symfony-messenger' => [['symfony/messenger'], ['Bridge/Symfony/Messenger'], null],
    'laravel' => [$laravel, ['Bridge/Laravel'], 'laravel.php'],
];

/** Runs commands at the same time and returns the output of those that failed. */
function runAll(array $commands): array
{
    $running = [];
    foreach ($commands as $name => $command) {
        $log = tmpfile();
        $running[$name] = [proc_open(['bash', '-ec', $command], [['file', '/dev/null', 'r'], $log, $log], $pipes), $log];
    }
    $failed = [];
    foreach ($running as $name => [$process, $log]) {
        if (proc_close($process) !== 0) {
            rewind($log);
            $failed[$name] = stream_get_contents($log);
        }
    }

    return $failed;
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$root = dirname(__DIR__);
$lowest = in_array('--prefer-lowest', $argv, true);
$work = sys_get_temp_dir() . '/dapr-package-' . bin2hex(random_bytes(4));
mkdir("$work/sdk", recursive: true);
register_shutdown_function(static fn() => exec('rm -rf ' . escapeshellarg($work)));

if ($failed = runAll(['archive' => "git -C '$root' archive HEAD | tar -x -C '$work/sdk'"])) {
    fail($failed['archive']);
}

$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$work/sdk", FilesystemIterator::SKIP_DOTS)) as $file) {
    $files[] = substr($file->getPathname(), strlen("$work/sdk/"));
}
if ($extra = preg_grep(SHIPPED, $files, PREG_GREP_INVERT)) {
    fail("The archive must not contain:\n  " . implode("\n  ", $extra));
}
$guides = array_map(static fn(string $path): string => 'docs/' . basename($path), glob("$root/docs/*.md"));
$guides = array_diff($guides, ['docs/state-machines.md']); // for people who work on the SDK
if ($missing = array_diff([...REQUIRED_FILES, ...$guides], $files)) {
    fail("The archive lacks:\n  " . implode("\n  ", $missing));
}

$composer = json_decode(file_get_contents("$root/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$suggested = array_filter(array_keys($composer['suggest']), static fn(string $name): bool => !str_starts_with($name, 'ext-'));
$installed = array_unique(array_merge(...array_column($projects, 0)));
// The framework bundle brings the rest of the Symfony app; the bridge itself does not refer to it.
if ($wrong = array_diff([...array_diff($suggested, $installed), ...array_diff($installed, $suggested)], ['symfony/framework-bundle'])) {
    fail('`suggest` in composer.json and the projects in this script differ: ' . implode(', ', $wrong));
}

$commands = [];
foreach ($projects as $name => [$packages, $parts, $script]) {
    $dir = "$work/$name";
    mkdir($dir);
    $require = ['dapr/php-sdk' => '2.0.0'];
    foreach ($packages as $package) {
        $source = str_starts_with($package, 'illuminate/') ? 'laravel/framework' : $package;
        $require[$package] = $composer['require-dev'][$source] ?? fail("$package has no version in require-dev");
    }
    file_put_contents("$dir/composer.json", json_encode([
        'repositories' => [[
            'type' => 'path',
            'url' => "$work/sdk",
            'options' => ['symlink' => false, 'versions' => ['dapr/php-sdk' => '2.0.0']],
        ]],
        'require' => $require,
    ], JSON_THROW_ON_ERROR));
    $commands[$name] = implode("\n", [
        "cd '$dir'",
        'composer update --no-interaction --no-progress --quiet' . ($lowest ? ' --prefer-lowest' : ''),
        "php '$root/scripts/package/load.php' '$dir' " . implode(' ', $parts),
        // ext-curl is optional.
        ...$script === null ? [] : [
            "php '$root/scripts/package/$script' '$dir'",
            "php -d disable_functions=curl_exec,curl_multi_exec '$root/scripts/package/$script' '$dir'",
        ],
    ]);
}

$failed = [];
// A few at a time, so that a runner with 4 cores is not overloaded.
foreach (array_chunk($commands, 4, preserve_keys: true) as $chunk) {
    $failed += runAll($chunk);
}
foreach ($failed as $name => $output) {
    fwrite(STDERR, "=== $name failed\n$output\n");
}
if ($failed) {
    exit(1);
}
printf("%d files; installed and checked with the %s versions: %s\n", count($files), $lowest ? 'lowest' : 'newest', implode(', ', array_keys($projects)));
