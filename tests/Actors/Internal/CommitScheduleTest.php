<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class CommitScheduleTest extends TestCase
{
    public function testNoWriteIsLostWhenACallArrivesDuringTheCommit(): void
    {
        $reference = new ActorReference('commit', 'SeamActor');
        $report = new ScheduleExplorer()->explore(
            scenario: static function (ScheduleSession $session) use ($reference): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());
                $harness->seams->suspendAt(Seams::TRANSPORT_COMMIT, Seams::LOAN);
                self::spawnTwoTurns($harness, $session, $reference);

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($reference): void {
                $harness->assertNoLostWrites();
                $harness->assertRefusalPurity();
                $harness->assertQuiescence($reference);
            },
            preemptionBound: 2,
        );

        self::assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        self::assertGreaterThanOrEqual(4, $report->schedulesExplored);
    }

    /** Checks the check above: without the ledger, the second call writes during the commit, which is too late. */
    public function testTheHarnessNoticesALostWrite(): void
    {
        $harness = ActorScheduleHarness::create(brokenGuard: true);
        $harness->seams->suspendOnce(Seams::TRANSPORT_COMMIT);
        $session = $harness->session();
        self::spawnTwoTurns($harness, $session, new ActorReference('broken', 'SeamActor'));
        self::assertSame(Seams::TRANSPORT_COMMIT, $session->start('turn-B')->suspension?->point);
        self::assertTrue($session->runToCompletion('turn-C')->returned());
        self::assertTrue($session->runToCompletion('turn-B')->returned());

        $this->expectException(AssertionFailedError::class);
        $harness->assertNoLostWrites();
    }

    private static function spawnTwoTurns(
        ActorScheduleHarness $harness,
        ScheduleSession $session,
        ActorReference $reference,
    ): void {
        $session->spawn('turn-B', static fn(): mixed => $harness->turn(
            $reference,
            static function (SeamActor $actor) use ($harness): void {
                $actor->writeValue('from-B');
                $harness->seams->point(Seams::LOAN);
            },
        ));
        $session->spawn('turn-C', static fn(): mixed => $harness->turn(
            $reference,
            static fn(SeamActor $actor) => $actor->writeSecondary('from-C'),
        ));
    }
}
