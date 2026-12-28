<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\State\StateItem;
use Dapr\Tests\Mocks\VirtualSidecar;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StateDeleteBatchTest extends TestCase
{
    public function testCancellingTheGroupCancelsEveryPendingDelete(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad'], defaultLatency: 9);
        Scheduler::get()->attach($sidecar);
        $state = new StateHandler($sidecar);

        try {
            Concurrent::all(
                static fn(): mixed => $state->get('s', 'bad'),
                static fn() => $state->delete('s', 'a', 'b'),
            );
            self::fail('Failure must be rethrown');
        } catch (DaprException) {
        }

        self::assertSame(['bad', 'a', 'b'], $sidecar->requested);
        self::assertSame([2, 1], [$sidecar->cancelled, $sidecar->now]);
    }

    public function testAFailingMemberCancelsTheOthers(): void
    {
        $conflict = [409, '{"errorCode":"ERR_STATE_CONFLICT","message":"etag"}'];
        $sidecar = new VirtualSidecar(['a' => 9], answers: static fn(string $path): ?array => str_ends_with($path, '/b') ? $conflict : null);
        Scheduler::get()->attach($sidecar);

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->delete('s', 'a', new StateItem('b', null, etag: 'stale')));
            self::fail('Conflict must be rethrown');
        } catch (EtagConflict) {
        }

        self::assertSame(['a', 'b'], $sidecar->requested);
        self::assertSame([1, 1], [$sidecar->cancelled, $sidecar->now], 'The delete of "a" must not be waited for');
    }

    public function testAnInvalidEtagOnALaterMemberSendsNothing(): void
    {
        $sidecar = new VirtualSidecar();
        try {
            new StateHandler($sidecar)->delete('s', 'a', new StateItem('b', null, etag: "bad\r\nvalue"));
            self::fail('Invalid ETag must be rejected');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([], $sidecar->requested, 'First delete must not be dispatched');
    }
}
