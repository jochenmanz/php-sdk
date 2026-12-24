<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NestedTurnScheduleTest extends TestCase
{
    public function testNestedRollbackSuspensionRefusesConcurrentTurnAndPreventsLostWrite(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('rollback-gap', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('initial');
        });

        $harness->seams->suspendOnce(Seams::CACHE_RESET);

        $session = $harness->session();

        $session->spawn('outer-A', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor) use (
            $harness,
        ): string {
            $harness->seams->point(Seams::LOAN, ['phase' => 'outer-waiting-for-nested']);
            $actor->writeValue('outer-after-rollback');

            return 'outer-completed';
        }));

        $session->spawn('nested-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): never {
            $actor->writeValue('nested-failing');
            throw new RuntimeException('nested boom');
        }));

        $session->spawn('concurrent-C', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): string {
            $actor->writeSecondary('from-C');

            return 'c-succeeded';
        }));

        $harness->seams->suspendOnce(Seams::LOAN);

        $this->assertSame(Seams::LOAN, $session->start('outer-A')->suspension?->point);

        $stepB = $session->start('nested-B');
        $this->assertTrue($stepB->isSuspended());
        $this->assertSame(Seams::CACHE_RESET, $stepB->suspension?->point);

        $stepC = $session->runToCompletion('concurrent-C');
        $this->assertTrue($stepC->threw(ActorBusy::class));

        $doneB = $session->runToCompletion('nested-B');
        $this->assertTrue($doneB->threw(RuntimeException::class));

        $doneA = $session->runToCompletion('outer-A');
        $this->assertTrue($doneA->returned());
        $this->assertSame('outer-completed', $doneA->returnValue);

        $this->assertSame([], $harness->world->wipedWrites());
        $this->assertSame('outer-after-rollback', $harness->world->sidecarState($key)['value'] ?? null);
        $this->assertArrayNotHasKey('secondary', $harness->world->sidecarState($key));
        $harness->assertNoLostWrites();
        $harness->assertRefusalPurity();
        $harness->assertQuiescence($ref);
    }

    public function testBoundedExplorerProvesNoLostWritesDuringNestedRollbackSuspension(): void
    {
        $explorer = new ScheduleExplorer();
        $ref = new ActorReference('rollback-explore', 'SeamActor');

        $report = $explorer->explore(
            scenario: static function (ScheduleSession $session) use ($ref): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());

                $harness->turn($ref, static function (SeamActor $a): void {
                    $a->writeValue('seed');
                });

                $harness->seams->suspendAt(Seams::CACHE_RESET);

                $session->spawn('outer-and-nested', static fn(): mixed => $harness->turn($ref, static function () use (
                    $harness,
                    $ref,
                ): void {
                    try {
                        $harness->turn($ref, static function (): never {
                            throw new RuntimeException('nested fail');
                        });
                    } catch (RuntimeException) {
                    }
                }));
                $session->spawn('turn-C', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): void {
                    $actor->writeSecondary('from-C');
                }));

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($ref): void {
                $harness->assertNoLostWrites();
                $harness->assertRefusalPurity();
                $harness->assertQuiescence($ref);
            },
            preemptionBound: 2,
        );

        $this->assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        $this->assertGreaterThanOrEqual(3, $report->schedulesExplored);
    }

    public function testEnclosingTurnFinishingDuringSuspendedNestedRollbackPoisonsAndDefersSettlementToRollbackOwner(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('poison-deferred', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $commitsBefore = count($harness->world->commits($key));

        $harness->seams->suspendOnce(Seams::LOAN);
        $harness->seams->suspendOnce(Seams::CACHE_RESET);

        $session = $harness->session();
        $session->spawn('outer-A', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor) use (
            $harness,
        ): string {
            $actor->writeValue('outer-uncommitted');
            $harness->seams->point(Seams::LOAN, ['phase' => 'outer-paused']);

            return 'outer-should-not-commit';
        }));
        $session->spawn('nested-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): never {
            $actor->writeSecondary('nested-uncommitted');
            throw new RuntimeException('nested boom');
        }));

        $this->assertSame(Seams::LOAN, $session->start('outer-A')->suspension?->point);

        $this->assertSame(Seams::CACHE_RESET, $session->start('nested-B')->suspension?->point);

        $doneA = $session->runToCompletion('outer-A');
        $this->assertTrue($doneA->threw(IllegalStateTransition::class));
        $this->assertCount($commitsBefore, $harness->world->commits($key), 'Poisoned outer turn must not commit');

        $doneB = $session->runToCompletion('nested-B');
        $this->assertTrue($doneB->threw(RuntimeException::class));

        $this->assertCount($commitsBefore, $harness->world->commits($key));
        $this->assertSame(['value' => 'seed'], $harness->world->sidecarState($key));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame([], $harness->world->persistedCache($key));
        $harness->assertNoLostWrites();
        $harness->assertQuiescence($ref);
    }

    public function testOuterTurnReturningAfterNestedAbandonOrFailedResetRollsBackClearsAndThrows(): void
    {
        $abandonHarness = ActorScheduleHarness::create();
        $refA = new ActorReference('poison-nested-abandon', 'SeamActor');
        $keyA = ActorWorld::keyOf($refA);

        $abandonHarness->turn($refA, static function (SeamActor $actor): void {
            $actor->writeValue('seed-a');
        });
        $commitsBeforeA = count($abandonHarness->world->commits($keyA));

        $abandonHarness->seams->suspendAt(Seams::LOAN);

        $sessionA = $abandonHarness->session();
        $sessionA->spawn('outer-A', static fn(): mixed => $abandonHarness->turn($refA, static function (SeamActor $actor) use (
            $abandonHarness,
        ): string {
            $actor->writeValue('outer-partial');
            $abandonHarness->seams->point(Seams::LOAN, ['who' => 'outer']);

            return 'outer-return';
        }));
        $sessionA->spawn('nested-B', static fn(): mixed => $abandonHarness->turn($refA, static function (SeamActor $actor) use (
            $abandonHarness,
        ): void {
            $actor->writeSecondary('nested-partial');
            $abandonHarness->seams->point(Seams::LOAN, ['who' => 'nested']);
        }));

        $this->assertSame(Seams::LOAN, $sessionA->start('outer-A')->suspension?->point);
        $this->assertSame(Seams::LOAN, $sessionA->start('nested-B')->suspension?->point);

        $abandoned = $sessionA->abandon('nested-B');
        $this->assertTrue($abandoned->unwound);
        $this->assertNull($abandoned->unwindError);

        $doneA = $sessionA->runToCompletion('outer-A');
        $this->assertTrue($doneA->threw(IllegalStateTransition::class));
        $this->assertCount($commitsBeforeA, $abandonHarness->world->commits($keyA), 'Outer turn must not commit');
        $this->assertSame(['value' => 'seed-a'], $abandonHarness->world->sidecarState($keyA));
        $this->assertCount(1, $abandonHarness->world->cacheClears($keyA));
        $this->assertSame([], $abandonHarness->world->persistedCache($keyA));
        $abandonHarness->assertNoLostWrites();
        $abandonHarness->assertQuiescence($refA);

        $resetHarness = ActorScheduleHarness::create();
        $refB = new ActorReference('poison-reset-throw', 'SeamActor');
        $keyB = ActorWorld::keyOf($refB);

        $resetHarness->turn($refB, static function (SeamActor $actor): void {
            $actor->writeValue('seed-b');
        });
        $commitsBeforeB = count($resetHarness->world->commits($keyB));

        $resetHarness->seams->failOnce(Seams::CACHE_RESET, new RuntimeException('cache reset boom'));

        $outerError = null;
        try {
            $resetHarness->turn($refB, static function (SeamActor $actor) use ($resetHarness, $refB): string {
                $actor->writeValue('outer-after-catch');
                try {
                    $resetHarness->turn($refB, static function (SeamActor $nested): never {
                        $nested->writeSecondary('nested-boom');
                        throw new RuntimeException('nested failure');
                    });
                } catch (RuntimeException) {
                }

                return 'outer-survived';
            });
        } catch (IllegalStateTransition $outerError) {
        }

        $this->assertInstanceOf(IllegalStateTransition::class, $outerError);
        $this->assertCount(
            $commitsBeforeB,
            $resetHarness->world->commits($keyB),
            'Poisoned outer turn must not commit',
        );
        $this->assertSame(['value' => 'seed-b'], $resetHarness->world->sidecarState($keyB));
        $this->assertCount(1, $resetHarness->world->cacheClears($keyB));
        $this->assertSame([], $resetHarness->world->persistedCache($keyB));
        $resetHarness->assertNoLostWrites();
        $resetHarness->assertQuiescence($refB);
    }

    public function testOuterTurnRolledBackAfterFailedNestedResetReportsAFailedCacheClear(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('poison-reset-clear-fail', 'SeamActor');

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $harness->seams->failOnce(Seams::CACHE_RESET, new RuntimeException('cache reset boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('clear boom'));

        $error = null;
        try {
            $harness->turn($ref, static function (SeamActor $actor) use ($harness, $ref): string {
                $actor->writeValue('outer-after-catch');
                try {
                    $harness->turn($ref, static function (SeamActor $nested): never {
                        $nested->writeSecondary('nested-boom');
                        throw new RuntimeException('nested failure');
                    });
                } catch (RuntimeException) {
                }

                return 'outer-survived';
            });
        } catch (RuntimeException $error) {
        }

        $this->assertSame('clear boom', $error?->getMessage());
        $this->assertSame(['value' => 'seed'], $harness->world->sidecarState(ActorWorld::keyOf($ref)));
        $harness->assertQuiescence($ref);
    }
}
