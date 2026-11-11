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
        if (!file_exists($baseDir)) {
            mkdir($baseDir, recursive: true);
        }
        $this->stateName = (string) mb_ereg_replace('([^\w\s\d\-_~,;\[\]\(\).])', '', $this->stateName);
        $this->stateName = (string) mb_ereg_replace('([\.]{2,})', '', $this->stateName);
        $this->cache_file = $baseDir . DIRECTORY_SEPARATOR . $this->stateName . '.actor';
        $this->unserializeCache();
    }

    private static function getBasePath(string $daprType, string $actorId): string
    {
        return (
            sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'actor-cache'
            . DIRECTORY_SEPARATOR
            . $daprType
            . DIRECTORY_SEPARATOR
            . $actorId
        );
    }

    /**
     * @inheritDoc
     */
    private function unserializeCache(): void
    {
        if (file_exists($this->cache_file)) {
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
        if (!file_exists($path)) {
            return;
        }
        $files = scandir($path);
        foreach ($files === false ? [] : $files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            unlink($path . DIRECTORY_SEPARATOR . $file);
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
