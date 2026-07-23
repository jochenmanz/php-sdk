#!/usr/bin/env php
<?php
/**
 * Post-generation fixup for protobuf-generated PHP files.
 *
 * Fixes PHPDoc syntax that mago's analyzer cannot parse:
 *   - array|\Google\Protobuf\Internal\MapField → array
 *   - int[] → array
 *   - \Google\Protobuf\StringValue[] → array
 */

$runtimeDir = __DIR__ . '/src/lib/Dapr/Workflow/Runtime';
$metadataDir = __DIR__ . '/src/lib/GPBMetadata';

$dirs = [$runtimeDir, $metadataDir];
$fixed = 0;

foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }

    foreach (glob($dir . '/*.php') as $file) {
        $content = file_get_contents($file);
        $original = $content;

        // Fix: array|\Google\Protobuf\Internal\MapField → array
        $content = str_replace(
            'array|\\Google\\Protobuf\\Internal\\MapField',
            'array',
            $content,
        );

        // Fix: int[] → array in @type and @param tags
        $content = preg_replace(
            '/(@type\s+)int\[\]/',
            '$1array',
            $content,
        );
        $content = preg_replace(
            '/(@param\s+)int\[\]/',
            '$1array',
            $content,
        );

        // Fix: \Google\Protobuf\StringValue[] → array in @type tags
        $content = preg_replace(
            '/(@type\s+)\\\\Google\\\\Protobuf\\\\StringValue\[\]/',
            '$1array',
            $content,
        );

        // Fix: \SomeClass[] → array in @type tags (generic repeated fields)
        $content = preg_replace(
            '/(@type\s+)\\\\[A-Za-z\\\\]+\[\]/',
            '$1array',
            $content,
        );

        if ($content !== $original) {
            file_put_contents($file, $content);
            $fixed++;
            echo "Fixed: " . basename($file) . "\n";
        }
    }
}

echo "\nFixed {$fixed} file(s).\n";
