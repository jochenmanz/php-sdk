<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal\Caches;

use Dapr\Actors\ActorReference;
use Dapr\Helpers\JsonHelper;
use Dapr\State\FileWriter;

/**
 * Class FileCache
 * @package Dapr\Actors\Internal\Caches
 */
// @infection-ignore-all — file I/O implementation details tested only via integration
// @mago-expect lint:cyclomatic-complexity — cache operations include filesystem safety checks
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
                throw new \RuntimeException('Symlink in actor cache path');
            }
            if (!is_dir($directory) && !mkdir($directory) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create actor cache directory');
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
                if (!is_array($decoded)) {
                    throw new \TypeError('Actor cache data must be a JSON object or array.');
                }
                $this->data = $decoded;
            } catch (\JsonException) {
                $this->data = [];
            }
        }
    }

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        $path = self::getBasePath($daprType, $actorId);
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'actor-cache';
        if (is_link($root) || is_link(dirname($path)) || is_link($path) || !is_dir($path)) {
            return;
        }
        $files = scandir($path);
        foreach ($files === false ? [] : $files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $entry = $path . DIRECTORY_SEPARATOR . $file;
            if (is_file($entry) || is_link($entry)) {
                unlink($entry);
            }
        }
        rmdir($path);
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
            throw new \RuntimeException('Symlink in actor cache path');
        }
        if ($this->data === []) {
            if (file_exists($this->cache_file)) {
                unlink($this->cache_file);
            }

            return;
        }

        // Same JSON representation Dapr stores; typed values are re-hydrated by ActorState
        FileWriter::write($this->cache_file, JsonHelper::encode($this->data));
    }
}
