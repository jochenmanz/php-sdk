<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Cache\MemoryCache;
use Dapr\Actors\Internal\CommitFlush;
use Dapr\Tests\Fixtures\AppCallback\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CommitFlushTest extends TestCase
{
    /** The commit has succeeded, so the caller sees no error. The log is the only place that tells what went wrong. */
    public function testACacheThatCannotBeWrittenAfterACommitIsClearedAndLogged(): void
    {
        $cache = new class(new ActorReference('a', 'T'), 'state') extends MemoryCache {
            /** @var list<string> */
            public array $calls = [];

            #[\Override]
            public function flushCache(): void
            {
                $this->calls[] = 'flush';
                throw new RuntimeException('disk full ' . count($this->calls));
            }

            #[\Override]
            public function reset(): void
            {
                $this->calls[] = 'reset';
                parent::reset();
            }
        };
        $logger = new RecordingLogger();

        self::assertFalse(CommitFlush::run($cache, $logger));

        self::assertSame(['flush', 'reset', 'flush'], $cache->calls);
        self::assertSame(['error', 'error'], array_column($logger->records, 0));
        self::assertSame(
            ['disk full 1', 'disk full 3'],
            array_map(static fn(array $record): string => $record[2]['exception']->getMessage(), $logger->records),
        );
    }
}
