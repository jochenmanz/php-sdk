<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Caches\FileCache;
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
}
