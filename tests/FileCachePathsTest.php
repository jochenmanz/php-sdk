<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\FileCache;
use PHPUnit\Framework\TestCase;

final class FileCachePathsTest extends TestCase
{
    public function testPersistentIsolationAndClear(): void
    {
        $type = 'test-' . bin2hex(random_bytes(12));
        $id = '../a/b';
        $first = new FileCache(new ActorReference($id, $type), 'a/b');
        $otherState = new FileCache(new ActorReference($id, $type), 'ab');
        $neighbor = new FileCache(new ActorReference('../a', $type), 'a/b');
        try {
            $first->setKey('value', 'first');
            $otherState->setKey('value', 'second');
            $neighbor->setKey('value', 'neighbor');
            $first->flushCache();
            $otherState->flushCache();
            $neighbor->flushCache();
            self::assertSame('first', new FileCache(new ActorReference($id, $type), 'a/b')->getKey('value'));
            self::assertSame('second', new FileCache(new ActorReference($id, $type), 'ab')->getKey('value'));
            $first->clearActor($type, $id);
            self::assertFalse(new FileCache(new ActorReference($id, $type), 'a/b')->hasKey('value'));
            self::assertSame('neighbor', new FileCache(new ActorReference('../a', $type), 'a/b')->getKey('value'));
        } finally {
            $first->clearActor($type, $id);
            $neighbor->clearActor($type, '../a');
        }
    }

    public function testACacheFileThatIsNotAJsonObjectIsDiscardedLikeACorruptOne(): void
    {
        $type = 'test-corrupt-' . bin2hex(random_bytes(12));
        $reference = new ActorReference('actor-1', $type);
        $cache = new FileCache($reference, 'state');
        $file =
            sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'actor-cache'
            . DIRECTORY_SEPARATOR
            . hash('sha256', $type)
            . DIRECTORY_SEPARATOR
            . hash('sha256', 'actor-1')
            . DIRECTORY_SEPARATOR
            . hash('sha256', 'state')
            . '.actor';

        try {
            $cache->setKey('value', 'persisted');
            $cache->flushCache();
            self::assertFileExists($file);

            foreach (['5', '"text"', 'true', '{broken'] as $content) {
                file_put_contents($file, $content);
                self::assertFalse(new FileCache($reference, 'state')->hasKey('value'), $content);
            }
        } finally {
            $cache->clearActor($type, 'actor-1');
        }
    }

    public function testClearActorNoOpsWhenDirectoryAbsentAndThrowsWhenEntryCannotBeRemoved(): void
    {
        $type = 'test-clear-' . bin2hex(random_bytes(12));
        $id = 'actor-1';
        $reference = new ActorReference($id, $type);
        $cache = new FileCache($reference, 'state');

        $baseDir =
            sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'actor-cache'
            . DIRECTORY_SEPARATOR
            . hash('sha256', $type)
            . DIRECTORY_SEPARATOR
            . hash('sha256', $id);
        $obstruction = $baseDir . DIRECTORY_SEPARATOR . '000-obstruction-dir';

        try {
            $cache->setKey('value', 'persisted');
            $cache->flushCache();

            // Place a subdirectory inside the actor cache directory so unlink/clearActor fails deterministically.
            mkdir($obstruction);
            $thrown = null;
            try {
                $cache->clearActor($type, $id);
            } catch (RuntimeException $thrown) {
            }

            self::assertInstanceOf(RuntimeException::class, $thrown);
            self::assertInstanceOf(\Dapr\Exceptions\DaprThrowable::class, $thrown);
            self::assertInstanceOf(\Dapr\Exceptions\CacheFailure::class, $thrown);
            self::assertTrue(
                new FileCache($reference, 'state')->hasKey('value'),
                'stale file still exists after failed clear',
            );

            rmdir($obstruction);
            $cache->clearActor($type, $id);
            self::assertDirectoryDoesNotExist($baseDir);

            // Clearing an already-absent actor cache directory is a clean no-op.
            $cache->clearActor($type, $id);
            self::assertFalse(new FileCache($reference, 'state')->hasKey('value'));
            $cache->clearActor($type, $id);

            // R2: An obstructed non-directory ancestor at the type path or actor path must throw RuntimeException
            // rather than treating `file_exists($path) === false` as a successful cleanup.
            $typeDir = dirname($baseDir);
            if (is_dir($typeDir)) {
                rmdir($typeDir);
            }
            file_put_contents($typeDir, 'not-a-directory');
            $ancestorError = null;
            try {
                $cache->clearActor($type, $id);
            } catch (RuntimeException $ancestorError) {
            } finally {
                if (is_file($typeDir)) {
                    unlink($typeDir);
                }
            }
            self::assertInstanceOf(
                \Dapr\Exceptions\DaprThrowable::class,
                $ancestorError,
                'non-directory type ancestor must fail clearActor() with a DaprThrowable',
            );
            self::assertInstanceOf(
                \Dapr\Exceptions\CacheFailure::class,
                $ancestorError,
                'non-directory type ancestor must fail clearActor()',
            );

            // R2 permission regression: when an existing actor cache directory sits beneath a type directory that the
            // process cannot traverse (0400: readable listing, no search/+x) or cannot read (0000), clearActor() must
            // throw RuntimeException rather than treating `file_exists($path) === false` as a clean no-op.
            $repopulated = new FileCache($reference, 'state');
            $repopulated->setKey('value', 'cached-again');
            $repopulated->flushCache();
            self::assertDirectoryExists($baseDir);

            foreach ([0o400, 0o000] as $restrictedMode) {
                chmod($typeDir, $restrictedMode);
                $permissionError = null;
                $restrictionEffective = false;
                try {
                    $restrictionEffective = !is_dir($baseDir);
                    if ($restrictionEffective) {
                        $cache->clearActor($type, $id);
                    }
                } catch (RuntimeException $permissionError) {
                } finally {
                    chmod($typeDir, 0o777);
                }
                if (!is_dir($baseDir)) {
                    self::fail('untraversable type directory must not remove actor directory');
                }
                if ($restrictionEffective) {
                    self::assertInstanceOf(
                        RuntimeException::class,
                        $permissionError,
                        sprintf('untraversable type directory (mode %04o) must fail clearActor()', $restrictedMode),
                    );
                }
            }
            $cache->clearActor($type, $id);
            self::assertDirectoryDoesNotExist($baseDir);
        } finally {
            if (is_dir($obstruction)) {
                rmdir($obstruction);
            }
            if (is_dir($baseDir)) {
                $cache->clearActor($type, $id);
            }
            $typeDir = dirname($baseDir);
            if (is_dir($typeDir) && scandir($typeDir) === ['.', '..']) {
                rmdir($typeDir);
            }
        }
    }
}
