<?php

declare(strict_types=1);

/*
 * Loads every class in the given parts of the installed SDK and checks that each class and function of another package
 * that those files name exists. `.` is everything outside `Bridge`.
 *
 *     php load.php <project> <part>...
 */

/** The attribute only helps PhpStorm; PHP never loads it. */
const NEVER_LOADED = ['JetBrains\PhpStorm\ArrayShape'];

[, $project] = $argv;
require "$project/vendor/autoload.php";

$src = "$project/vendor/dapr/php-sdk/src";
$errors = [];
$count = 0;

function known(string $name): bool
{
    return (
        class_exists($name)
        || interface_exists($name)
        || trait_exists($name)
        || function_exists($name)
        || in_array($name, NEVER_LOADED, true)
        || str_starts_with($name, 'Swoole\\') && !extension_loaded('swoole')
    );
}

/** @return iterable<string> names from other packages: imports, and names written with a leading backslash */
function foreignNames(string $code): iterable
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        static fn(PhpToken $token): bool => !$token->isIgnorable(),
    ));
    foreach ($tokens as $i => $token) {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            yield substr($token->text, 1);
        }
        if (!$token->is(T_USE)) {
            continue;
        }
        $name = $tokens[$i + 1]->is([T_FUNCTION, T_CONST]) ? $tokens[$i + 2] : $tokens[$i + 1];
        if ($name->is(T_NAME_QUALIFIED)) {
            yield $name->text;
        }
    }
}

foreach (array_slice($argv, 2) as $part) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$src/$part", FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen("$src/$part/"));
        if ($part !== '.') {
            $path = "$part/$path";
        }
        // The cache pool, the lock store and the Messenger transport have projects of their own.
        $elsewhere = match ($part) {
            '.' => '~^Bridge/~',
            'Bridge/Symfony' => '~^Bridge/Symfony/(Cache|Lock|Messenger)/~',
            default => '~^$~',
        };
        if ($file->getExtension() !== 'php' || $file->getFilename()[0] === '.' || preg_match($elsewhere, $path)) {
            continue;
        }
        $count++;
        try {
            foreach (foreignNames(file_get_contents($file->getPathname())) as $name) {
                if (!str_starts_with($name, 'Dapr\\') && !known($name)) {
                    $errors["$path needs $name"] = true;
                }
            }
            $class = 'Dapr\\' . strtr(substr($path, 0, -4), '/', '\\');
            if (!str_contains($path, '/Resources/') && !known($class)) {
                $errors["$path does not declare $class"] = true;
            }
        } catch (Error $error) {
            $errors["$path: {$error->getMessage()}"] = true;
        }
    }
}

if ($errors !== [] || $count === 0) {
    echo $count === 0 ? "No files found\n" : implode("\n", array_keys($errors)) . "\n";
    exit(1);
}
echo "Loaded $count files\n";
