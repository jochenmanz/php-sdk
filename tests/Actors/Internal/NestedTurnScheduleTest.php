<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** What happens while a failed nested turn waits for the rollback of the states that it shares. */
final class NestedTurnScheduleTest extends TestCase
{
    public function testNoWriteIsLostWhenACallArrivesDuringTheRollback(): void
    {
        $reference = new ActorReference('rollback', 'SeamActor');
        $report = new ScheduleExplorer()->explore(
            scenario: static function (ScheduleSession $session) use ($reference): ActorScheduleHarness {
                $harness = self::seeded($reference);
                $session->onFiberUnwound($harness->bindUnwindHandler());
                $harness->seams->suspendAt(Seams::STATE_HYDRATE);
                $session->spawn('outer', static fn(): mixed => $harness->turn(
                    $reference,
                    static function (SeamActor $actor) use ($harness, $reference): void {
                        self::failNested($harness, $reference);
                        $actor->writeValue('outer-after-rollback');
                    },
                ));
                $session->spawn('turn-C', static fn(): mixed => $harness->turn(
                    $reference,
                    static fn(SeamActor $actor) => $actor->writeSecondary('from-C'),
                ));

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
        self::assertGreaterThanOrEqual(3, $report->schedulesExplored);
    }

    public function testAnEnclosingTurnThatEndsDuringTheRollbackFailsAndCommitsNothing(): void
    {
        $reference = new ActorReference('leaves-early', 'SeamActor');
        [$harness, $session] = $this->outerAndWaitingRollback($reference);

        self::assertTrue($session->runToCompletion('outer')->threw(IllegalStateTransition::class));
        self::assertTrue($session->runToCompletion('nested')->threw(RuntimeException::class));

        self::assertCommittedOnlyTheSeed($harness, $reference);
        $harness->assertQuiescence($reference);
    }

    public function testAnEnclosingTurnFailsAfterARollbackThatWasAbandoned(): void
    {
        $reference = new ActorReference('abandoned', 'SeamActor');
        [$harness, $session] = $this->outerAndWaitingRollback($reference);

        self::assertNull($session->abandon('nested')->unwindError);
        self::assertTrue($session->runToCompletion('outer')->threw(IllegalStateTransition::class));

        self::assertCommittedOnlyTheSeed($harness, $reference);
        $harness->assertQuiescence($reference);
    }

    public function testAnEnclosingTurnFailsAfterARollbackThatFailed(): void
    {
        $reference = new ActorReference('failed', 'SeamActor');
        $harness = self::seeded($reference);
        $harness->seams->failOnce(Seams::STATE_HYDRATE, new RuntimeException('cannot be read'));

        $failure = null;
        try {
            $harness->turn($reference, static function (SeamActor $actor) use ($harness, $reference): void {
                self::failNested($harness, $reference);
                $actor->writeValue('outer-after-rollback');
            });
        } catch (IllegalStateTransition $failure) {
        }

        self::assertNotNull($failure);
        self::assertCommittedOnlyTheSeed($harness, $reference);
        $harness->assertQuiescence($reference);
    }

    public function testACancellationDuringTheRollbackIsNotSwallowed(): void
    {
        $reference = new ActorReference('cancelled', 'SeamActor');
        $harness = self::seeded($reference);
        $harness->seams->failOnce(Seams::STATE_HYDRATE, new TaskCancelled());

        $failure = null;
        try {
            $harness->turn($reference, static fn() => $harness->turn($reference, self::failing(...)));
        } catch (Throwable $failure) {
        }

        self::assertInstanceOf(TaskCancelled::class, $failure);
        self::assertCommittedOnlyTheSeed($harness, $reference);
        $harness->assertQuiescence($reference);
    }

    /** @return array{ActorScheduleHarness, ScheduleSession} the turn `outer` is paused, and `nested` waits in its rollback */
    private function outerAndWaitingRollback(ActorReference $reference): array
    {
        $harness = self::seeded($reference);
        $harness->seams->suspendOnce(Seams::LOAN)->suspendOnce(Seams::STATE_HYDRATE);
        $session = $harness->session();
        $session->spawn('outer', static fn(): mixed => $harness->turn(
            $reference,
            static function (SeamActor $actor) use ($harness): void {
                $actor->writeSecondary('outer');
                $harness->seams->point(Seams::LOAN);
            },
        ));
        $session->spawn('nested', static fn(): mixed => $harness->turn($reference, self::failing(...)));
        self::assertSame(Seams::LOAN, $session->start('outer')->suspension?->point);
        self::assertSame(Seams::STATE_HYDRATE, $session->start('nested')->suspension?->point);

        return [$harness, $session];
    }

    private static function seeded(ActorReference $reference): ActorScheduleHarness
    {
        $harness = ActorScheduleHarness::create();
        $harness->turn($reference, static fn(SeamActor $actor) => $actor->writeValue('seed'));

        return $harness;
    }

    private static function failNested(ActorScheduleHarness $harness, ActorReference $reference): void
    {
        try {
            $harness->turn($reference, self::failing(...));
        } catch (RuntimeException) {
        }
    }

    private static function failing(SeamActor $actor): never
    {
        $actor->writeValue('nested');

        throw new RuntimeException('nested turn fails');
    }

    private static function assertCommittedOnlyTheSeed(ActorScheduleHarness $harness, ActorReference $reference): void
    {
        self::assertSame(['value' => ['text' => 'seed']], $harness->world->sidecarState(ActorWorld::keyOf($reference)));
    }
}
