<?php

// Points the examples at the SDK in this checkout instead of the published package.
// Each example gets a copy of the SDK in `.sdk`, so its mounted source and dependencies are self-contained,
// registered as a path repository, and its composer.lock is refreshed from it.

$examples = [
    'actor',
    'secrets',
];

function copyTree(string $from, string $to): void
{
    @mkdir($to, 0o755, true);
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($items as $item) {
        $target = $to . '/' . $items->getSubPathname();
        if ($item->isDir()) {
            @mkdir($target, 0o755, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

function deleteTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

$root = dirname(__DIR__);
$sdkComposer = json_decode(file_get_contents("$root/composer.json"), true, flags: JSON_THROW_ON_ERROR);
// Only what consumers install: the library source and its manifest, without the dev tooling.
unset($sdkComposer['require-dev'], $sdkComposer['scripts'], $sdkComposer['autoload-dev']);

foreach ($examples as $example) {
    $dir = "$root/examples/$example";
    $composer = json_decode(file_get_contents("$dir/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    if (!isset($composer['require']['jochenmanz/dapr-php-sdk'])) {
        continue;
    }

    deleteTree("$dir/.sdk");
    copyTree("$root/src", "$dir/.sdk/src");
    file_put_contents(
        "$dir/.sdk/composer.json",
        json_encode($sdkComposer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );

    $composer['repositories'] = [['type' => 'path', 'url' => '.sdk', 'options' => ['symlink' => false]]];
    $composer['require']['jochenmanz/dapr-php-sdk'] = '*@dev';
    file_put_contents(
        "$dir/composer.json",
        json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );

    passthru('composer update --no-interaction --no-progress --working-dir=' . escapeshellarg($dir), $status);
    if ($status !== 0) {
        fwrite(STDERR, "composer update failed for example $example\n");
        exit($status);
    }
}
