<?php

declare(strict_types=1);

namespace Dapr\Actors\Cache;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\CacheFailure;
use Dapr\Helpers\JsonHelper;
use Dapr\State\FileWriter;

/**
 * Class FileCache
 * @package Dapr\Actors\Cache
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — cache operations include filesystem safety checks
class FileCache extends MemoryCache implements CacheInterface
{
    private readonly string $cache_file;

    /**
     * @inheritDoc
     */
    public function __construct(
        private readonly ActorReference $reference,
        private string $stateName,
    ) {
        parent::__construct($this->reference, $this->stateName);
        $baseDir = self::getBasePath($this->reference->getActorType(), $this->reference->getActorId());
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

    /**
     * @inheritDoc
     */
    private function unserializeCache(): void
    {
        if (!is_link($this->cache_file) && file_exists($this->cache_file)) {
            try {
                // @mago-expect analysis:mixed-assignment — JSON can decode to any value; the array boundary is checked immediately below
                $decoded = JsonHelper::decode((string) file_get_contents($this->cache_file));
                // The cache only holds copies, so a file of another shape is discarded like a corrupt one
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

    /** Removes a cached file or link. A directory or anything else in its place is not the cache's own: it throws. */
    private static function removeEntry(string $entry): void
    {
        if (!is_file($entry) && !is_link($entry)) {
            throw new CacheFailure('Unable to clear actor cache entry');
        }
        // A failed unlink is fine when the entry is gone anyway, as when another process removed it first
        if (!unlink($entry) && (file_exists($entry) || is_link($entry))) {
            throw new CacheFailure('Unable to clear actor cache entry');
        }
    }

    /**
     * Verifies `$parent` is a readable directory and checks whether `$childName` exists inside it as an accessible
     * directory `$childPath`. Throws when `$parent` cannot be read or `$childName` exists but is not an accessible
     * directory (for example, a non-directory file or an ancestor that lost search permission).
     */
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
     * @inheritDoc
     */
    #[\Override]
    public function flushCache(): void
    {
        $this->serializeCache();
    }

    /**
     * @inheritDoc
     *
     * @return void
     */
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

        // Same JSON representation Dapr stores; typed values are re-hydrated by ActorState
        FileWriter::write($this->cache_file, JsonHelper::encode($this->data));
    }
}
