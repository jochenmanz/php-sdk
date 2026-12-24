<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Cache\MemoryCache;
use Dapr\Exceptions\Internal\CacheFailure;
use Dapr\Helpers\Internal\FileWriter;
use Dapr\Helpers\Internal\JsonHelper;

// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods — cache operations include filesystem safety checks
class FileCache extends MemoryCache
{
    private readonly string $cache_file;

    public function __construct(
        private readonly ActorReference $reference,
        private string $stateName,
    ) {
        parent::__construct($this->reference, $this->stateName);
        $baseDir = self::getBasePath($this->reference->actorType, $this->reference->id);
        self::ensureDirectory($baseDir);
        $this->cache_file = $baseDir . DIRECTORY_SEPARATOR . hash('sha256', $this->stateName) . '.actor';
        $this->unserializeCache();
    }

    private static function getBasePath(string $daprType, string $actorId): string
    {
        return (
            sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'actor-cache'
            . DIRECTORY_SEPARATOR
            . hash('sha256', $daprType)
            . DIRECTORY_SEPARATOR
            . hash('sha256', $actorId)
        );
    }

    private static function ensureDirectory(string $path): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'actor-cache';
        foreach ([$root, dirname($path), $path] as $directory) {
            if (is_link($directory)) {
                throw new CacheFailure('Symlink in actor cache path');
            }
            if (!is_dir($directory) && !mkdir($directory, 0o700) && !is_dir($directory)) {
                throw new CacheFailure('Unable to create actor cache directory');
            }
        }
    }

    private function unserializeCache(): void
    {
        if (!is_link($this->cache_file) && file_exists($this->cache_file)) {
            try {
                // @mago-expect analysis:mixed-assignment — JSON can decode to any value; the array boundary is checked immediately below
                $decoded = JsonHelper::decode((string) file_get_contents($this->cache_file));
                // The cache holds copies only; discard unexpected JSON shapes just like corrupt files.
                $this->data = is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                $this->data = [];
            }
        }
    }

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        $path = self::getBasePath($daprType, $actorId);
        $typeDir = dirname($path);
        $root = dirname($typeDir);
        if (is_link($root) || is_link($typeDir) || is_link($path)) {
            throw new CacheFailure('Symlink in actor cache path');
        }
        foreach ([
            [dirname($root), $root],
            [$root,          $typeDir],
            [$typeDir,       $path],
        ] as [$parent, $child]) {
            if (!self::directoryHasChild($parent, basename($child), $child)) {
                return;
            }
        }
        self::removeDirectory($path);
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_readable($path)) {
            throw new CacheFailure('Unable to read actor cache directory');
        }
        $files = scandir($path);
        if ($files === false) {
            throw new CacheFailure('Unable to read actor cache directory');
        }
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            self::removeEntry($path . DIRECTORY_SEPARATOR . $file);
        }
        if (!rmdir($path) || is_dir($path)) {
            throw new CacheFailure('Unable to remove actor cache directory');
        }
    }

    private static function removeEntry(string $entry): void
    {
        if (!is_file($entry) && !is_link($entry)) {
            throw new CacheFailure('Unable to clear actor cache entry');
        }
        // Ignore unlink failures when the entry is already gone (e.g., removed concurrently by another process).
        if (!unlink($entry) && (file_exists($entry) || is_link($entry))) {
            throw new CacheFailure('Unable to clear actor cache entry');
        }
    }

    private static function directoryHasChild(string $parent, string $childName, string $childPath): bool
    {
        if (!is_dir($parent)) {
            throw new CacheFailure('Actor cache ancestor is not an accessible directory');
        }
        if (!is_readable($parent)) {
            throw new CacheFailure('Unable to read actor cache ancestor directory');
        }
        $entries = scandir($parent);
        if ($entries === false) {
            throw new CacheFailure('Unable to read actor cache ancestor directory');
        }
        if (!in_array($childName, $entries, true)) {
            return false;
        }
        if (!is_dir($childPath)) {
            throw new CacheFailure('Actor cache path is not an accessible directory');
        }

        return true;
    }

    /**
     * The cache file mirrors the sidecar's committed state. It is deleted on the first mutation, before the sidecar
     * can hold a newer value, and rewritten only when the runtime flushes after a confirmed commit. A lost commit
     * response or mid-turn crash therefore never leaves a stale file for the next activation in any process.
     */
    #[\Override]
    public function setKey(string $key, mixed $data): void
    {
        $this->dropFile();
        parent::setKey($key, $data);
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->dropFile();
        parent::evict($key);
    }

    #[\Override]
    public function flushCache(): void
    {
        $this->serializeCache();
    }

    private function dropFile(): void
    {
        clearstatcache(true, $this->cache_file);
        if (is_file($this->cache_file) || is_link($this->cache_file)) {
            self::removeEntry($this->cache_file);
        }
    }

    private function serializeCache(): void
    {
        self::ensureDirectory(dirname($this->cache_file));
        if (is_link($this->cache_file)) {
            throw new CacheFailure('Symlink in actor cache path');
        }
        if ($this->data === []) {
            if (file_exists($this->cache_file) && !unlink($this->cache_file) && file_exists($this->cache_file)) {
                throw new CacheFailure('Unable to remove empty actor cache file');
            }

            return;
        }

        FileWriter::write($this->cache_file, JsonHelper::encode($this->data));
    }
}
