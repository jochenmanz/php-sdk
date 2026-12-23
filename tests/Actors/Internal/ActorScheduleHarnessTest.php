<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\SeamActorState;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ActorScheduleHarnessTest extends TestCase
{
    public function testStateCommitGuardRefusesAWriteWhenSettlementAdmissionIsBypassed(): void
    {
        $harness = ActorScheduleHarness::create(brokenGuard: true);
        $ref = new ActorReference('mut-r15', 'SeamActor');
        $harness->seams->suspendOnce(Seams::TRANSPORT_COMMIT);
        $session = $harness->session();
        $session->spawn('turn-B', static fn() => $harness->turn($ref, static fn(SeamActor $a) => $a->writeValue('from-B')));
        $session->spawn('turn-C', static fn() => $harness->turn($ref, static fn(SeamActor $a) => $a->writeSecondary('from-C')));
        self::assertSame(Seams::TRANSPORT_COMMIT, $session->start('turn-B')->suspension?->point);
        self::assertTrue($session->runToCompletion('turn-C')->threw(\Dapr\Exceptions\IllegalStateTransition::class));
        self::assertTrue($session->runToCompletion('turn-B')->returned());
        $harness->assertNoLostWrites();
    }

    public function testSettlementRefusesConcurrentTurnDuringOutermostCommitAndPreventsLostWrite(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('order-1', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->seams->suspendOnce(Seams::TRANSPORT_COMMIT);

        $session = $harness->session();
        $session->spawn('turn-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): string {
            $actor->writeValue('from-B');

            return 'ok-B';
        }));
        $session->spawn('turn-C', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): string {
            $actor->writeSecondary('from-C');

            return 'ok-C';
        }));

        $stepB = $session->start('turn-B');
        $this->assertTrue($stepB->isSuspended());
        $this->assertSame(Seams::TRANSPORT_COMMIT, $stepB->suspension?->point);

        $stepC = $session->runToCompletion('turn-C');
        $this->assertTrue($stepC->threw(ActorBusy::class));

        $doneB = $session->runToCompletion('turn-B');
        $this->assertTrue($doneB->returned());
        $this->assertSame('ok-B', $doneB->returnValue);

        $this->assertSame(['value' => 'from-B'], $harness->world->sidecarState($key));
        $harness->assertNoLostWrites();
        $harness->assertRefusalPurity();
        $harness->assertQuiescence($ref);
    }

    public function testBoundedExplorerProvesNoLostWritesDuringOutermostCommitSettlement(): void
    {
        $explorer = new ScheduleExplorer();
        $ref = new ActorReference('order-2', 'SeamActor');

        $report = $explorer->explore(
            scenario: static function (ScheduleSession $session) use ($ref): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());
                $harness->seams->suspendAt(Seams::TRANSPORT_COMMIT, Seams::CACHE_FLUSH);

                $session->spawn('turn-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): void {
                    $actor->writeValue('from-B');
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
        $this->assertGreaterThanOrEqual(4, $report->schedulesExplored);
    }

    public function testOverlappingDeactivationsOfHeldActivationRunHookOnceAndClearCacheOnce(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('held-1', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        /** @var SeamActor $actor */
        $actor = $harness->turn($ref, static function (SeamActor $a): SeamActor {
            $a->writeValue('gen-1');

            return $a;
        });
        $this->assertSame(1, $actor->generation());
        $this->assertNotSame([], $harness->world->persistedCache($key));

        $harness->seams->suspendAt(Seams::ACTOR_ON_DEACTIVATION, Seams::CACHE_CLEAR_ACTOR);

        $session = $harness->session();
        $session->spawn('deact-1', static fn() => $harness->deactivate($actor));
        $session->spawn('deact-2', static fn() => $harness->deactivate($actor));
        $session->spawn('deact-3', static fn() => $harness->deactivate($actor));

        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-1')->suspension?->point);

        $done2 = $session->runToCompletion('deact-2');
        $this->assertTrue($done2->returned());

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $session->resume('deact-1')->suspension?->point);

        $this->assertTrue($session->runToCompletion('deact-3')->threw(ActorBusy::class));

        $done1 = $session->runToCompletion('deact-1');
        $this->assertTrue($done1->returned());

        $this->assertCount(1, $harness->world->hooks('onDeactivation'));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame([], $harness->world->persistedCache($key));
        $harness->assertSingleClearing($ref);
        $harness->assertReplacementIntegrity($ref);
        $harness->assertRefusalPurity();
        $harness->assertQuiescence($ref);
    }

    public function testOverlappingDeactivationsOfUnheldInstanceHoldEvictingAndClearCacheOnce(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('unheld-1', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->world->seedPersistedCache($ref, SeamActorState::class, ['value' => 'stale'], 0);
        $unheld = $harness->createUnheldActor('unheld-1');

        $harness->seams->suspendAt(Seams::ACTOR_ON_DEACTIVATION, Seams::CACHE_CLEAR_ACTOR);

        $session = $harness->session();
        $session->spawn('deact-1', static fn() => $harness->deactivate($unheld, 'SeamActor'));
        $session->spawn('deact-2', static fn() => $harness->deactivate($unheld, 'SeamActor'));
        $session->spawn('turn-during-evict', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('blocked-by-evicting');
        }));

        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-1')->suspension?->point);

        $this->assertTrue($session->runToCompletion('deact-2')->threw(ActorBusy::class));
        $this->assertTrue($session->runToCompletion('turn-during-evict')->threw(ActorBusy::class));

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $session->resume('deact-1')->suspension?->point);
        $this->assertTrue($session->runToCompletion('deact-1')->returned());

        $this->assertCount(1, $harness->world->hooks('onDeactivation'));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame([], $harness->world->persistedCache($key));
        $harness->assertSingleClearing($ref);
        $harness->assertReplacementIntegrity($ref);
        $harness->assertRefusalPurity();
        $harness->assertQuiescence($ref);
    }

    public function testLateDeactivationCompletionPreservesReplacementActivationCacheForHeldAndUnheldInstances(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('replace-held', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        /** @var SeamActor $gen1 */
        $gen1 = $harness->turn($ref, static function (SeamActor $a): SeamActor {
            $a->writeValue('gen-1');

            return $a;
        });

        $harness->seams->suspendOnce(Seams::ACTOR_ON_DEACTIVATION);
        $session = $harness->session();
        $session->spawn('deact-slow', static fn() => $harness->deactivate($gen1));
        $session->spawn('deact-fast', static fn() => $harness->deactivate($gen1));
        $session->spawn('replacement', static fn(): SeamActor => $harness->turn($ref, static function (SeamActor $a): SeamActor {
            $a->writeValue('gen-2');

            return $a;
        }));

        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-slow')->suspension?->point);
        $this->assertTrue($session->runToCompletion('deact-fast')->returned());
        $this->assertTrue($session->runToCompletion('deact-slow')->returned());

        $repResult = $session->runToCompletion('replacement');
        $this->assertTrue($repResult->returned());
        $this->assertInstanceOf(SeamActor::class, $repResult->returnValue);
        $this->assertSame(2, $repResult->returnValue->generation());

        $this->assertCount(1, $harness->world->hooks('onDeactivation'));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame(['value' => 'gen-2'], $harness->world->persistedCache($key)[SeamActorState::class]['data']);
        $harness->assertSingleClearing($ref);
        $harness->assertReplacementIntegrity($ref);
        $harness->assertNoLostWrites();

        $unheldHarness = ActorScheduleHarness::create();
        $unheldRef = new ActorReference('replace-unheld', 'SeamActor');
        $unheldKey = ActorWorld::keyOf($unheldRef);
        $unheld = $unheldHarness->createUnheldActor('replace-unheld');

        $unheldHarness->turn($unheldRef, static function (SeamActor $a): void {
            $a->writeValue('fresh-gen-1');
        });

        $unheldHarness->seams->suspendOnce(Seams::ACTOR_ON_DEACTIVATION);
        $unheldSession = $unheldHarness->session();
        $unheldSession->spawn('deact-unheld', static fn() => $unheldHarness->deactivate($unheld, 'SeamActor'));

        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $unheldSession->start('deact-unheld')->suspension?->point);
        $this->assertTrue($unheldSession->runToCompletion('deact-unheld')->returned());

        $this->assertCount(0, $unheldHarness->world->cacheClears($unheldKey));
        $this->assertSame(
            ['value' => 'fresh-gen-1'],
            $unheldHarness->world->persistedCache($unheldKey)[SeamActorState::class]['data'],
        );
        $unheldHarness->assertSingleClearing($unheldRef);
        $unheldHarness->assertReplacementIntegrity($unheldRef);
        $unheldHarness->assertNoLostWrites();
        $unheldHarness->assertQuiescence($unheldRef);
    }

    public function testUnheldDeactivationDefersToActivatingReplacementAndClearsOnceIfActivationFails(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('r24-1', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->world->seedPersistedCache($ref, SeamActorState::class, ['value' => 'stale'], 0);
        $unheld = $harness->createUnheldActor('r24-1');

        $harness->seams->suspendOnce(Seams::ACTOR_ON_ACTIVATION);
        $harness->seams->failOnce(Seams::ACTOR_ON_ACTIVATION, new RuntimeException('activation boom'));

        $session = $harness->session();
        $session->spawn('failing-activation', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('unreachable');
        }));
        $session->spawn('deact-unheld', static fn() => $harness->deactivate($unheld, 'SeamActor'));

        $this->assertSame(Seams::ACTOR_ON_ACTIVATION, $session->start('failing-activation')->suspension?->point);

        $this->assertTrue($session->runToCompletion('deact-unheld')->returned());
        $this->assertCount(0, $harness->world->cacheClears($key));

        $actResult = $session->runToCompletion('failing-activation');
        $this->assertTrue($actResult->threw(NotFound::class));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame([], $harness->world->persistedCache($key));
        $harness->assertSingleClearing($ref);
        $harness->assertReplacementIntegrity($ref);
        $harness->assertQuiescence($ref);
    }

    public function testBoundedExplorerProvesSingleClearingAndReplacementIntegrityAcrossOverlappingDeactivations(): void
    {
        $explorer = new ScheduleExplorer();
        $ref = new ActorReference('explore-clear', 'SeamActor');

        $report = $explorer->explore(
            scenario: static function (ScheduleSession $session) use ($ref): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());

                /** @var SeamActor $gen1 */
                $gen1 = $harness->turn($ref, static function (SeamActor $a): SeamActor {
                    $a->writeValue('gen-1');

                    return $a;
                });

                $harness->seams->suspendAt(Seams::ACTOR_ON_DEACTIVATION, Seams::CACHE_CLEAR_ACTOR);

                $session->spawn('deact-1', static fn() => $harness->deactivate($gen1));
                $session->spawn('deact-2', static fn() => $harness->deactivate($gen1));
                $session->spawn('turn-after', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
                    $a->writeValue('gen-next');
                }));

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($ref): void {
                $harness->assertSingleClearing($ref);
                $harness->assertReplacementIntegrity($ref);
                $harness->assertNoLostWrites();
                $harness->assertRefusalPurity();
            },
            preemptionBound: 2,
        );

        $this->assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        $this->assertGreaterThan(5, $report->schedulesExplored);
    }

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

    public function testAbandonedFiberDuringOnActivationUnwindsCleanlyAndQuiesces(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('abandoned-on-act', 'SeamActor');

        $harness->seams->suspendOnce(Seams::ACTOR_ON_ACTIVATION);

        $session = $harness->session();
        $session->spawn('activating', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('never-reaches-loan');
        }));

        $step = $session->start('activating');
        $this->assertSame(Seams::ACTOR_ON_ACTIVATION, $step->suspension?->point);

        $abandoned = $session->abandon('activating');
        $this->assertTrue($abandoned->unwound);
        $this->assertNull($abandoned->unwindError);

        $harness->assertQuiescence($ref);
    }

    public function testAbandonedFiberDuringFactoryMakeUnwindsCleanlyAndQuiesces(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('abandoned-factory', 'SeamActor');

        $harness->seams->suspendOnce(
            Seams::FACTORY_MAKE,
            static fn(array $ctx): bool => ($ctx['kind'] ?? null) === 'actor',
        );

        $session = $harness->session();
        $session->spawn('activating-factory', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('never-runs');
        }));

        $step = $session->start('activating-factory');
        $this->assertSame(Seams::FACTORY_MAKE, $step->suspension?->point);

        $abandoned = $session->abandon('activating-factory');
        $this->assertTrue($abandoned->unwound);
        $this->assertNull($abandoned->unwindError);

        $harness->assertQuiescence($ref);
    }

    public function testAbandonedFiberDuringActiveTurnUnwindsMarksDirtyAndNextTurnRecoversCleanly(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('abandoned-turn', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->seams->suspendOnce(Seams::LOAN);

        $session = $harness->session();
        $session->spawn('abandoned-turn', static function () use ($harness, $ref): mixed {
            return $harness->turn($ref, static function (SeamActor $actor) use ($harness): void {
                $actor->writeValue('partial-uncommitted');
                $harness->seams->point(Seams::LOAN);
            });
        });

        $step = $session->start('abandoned-turn');
        $this->assertSame(Seams::LOAN, $step->suspension?->point);

        $abandoned = $session->abandon('abandoned-turn');
        $this->assertTrue($abandoned->unwound);
        $this->assertNull($abandoned->unwindError);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('after-abandon');
        });

        $this->assertSame(2, $harness->world->latestGeneration($key));
        $this->assertCount(1, $harness->world->cacheClears($key));
        $this->assertSame(['value' => 'after-abandon'], $harness->world->sidecarState($key));
        $harness->assertNoLostWrites();
        $harness->assertReplacementIntegrity($ref);
        $harness->assertQuiescence($ref);
    }

    public function testAbandonedFiberInClearingAndEvictingMarksDirtyAndNextActivationClearsStaleCache(): void
    {
        $vacantHarness = ActorScheduleHarness::create();
        $vacantRef = new ActorReference('abandoned-evict', 'SeamActor');
        $vacantKey = ActorWorld::keyOf($vacantRef);

        $vacantHarness->world->seedPersistedCache($vacantRef, SeamActorState::class, ['value' => 'stale-vacant'], 0);
        $unheld = $vacantHarness->createUnheldActor('abandoned-evict');

        $vacantHarness->seams->suspendOnce(Seams::CACHE_CLEAR_ACTOR);

        $vacantSession = $vacantHarness->session();
        $vacantSession->spawn('evicting', static fn() => $vacantHarness->deactivate($unheld, 'SeamActor'));

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $vacantSession->start('evicting')->suspension?->point);
        $abandonedVacant = $vacantSession->abandon('evicting');
        $this->assertTrue($abandonedVacant->unwound);
        $this->assertNull($abandonedVacant->unwindError);

        $this->assertSame(
            ['value' => 'stale-vacant'],
            $vacantHarness->world->persistedCache($vacantKey)[SeamActorState::class]['data'],
        );

        $observedVacant = $vacantHarness->turn($vacantRef, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertNull($observedVacant, 'Pre-activation clearActor() must wipe stale cache before resolveStates()');
        $this->assertCount(1, $vacantHarness->world->cacheClears($vacantKey));
        $vacantHarness->assertReplacementIntegrity($vacantRef);
        $vacantHarness->assertQuiescence($vacantRef);

        $retireHarness = ActorScheduleHarness::create();
        $retireRef = new ActorReference('abandoned-retire', 'SeamActor');
        $retireKey = ActorWorld::keyOf($retireRef);

        /** @var SeamActor $gen1 */
        $gen1 = $retireHarness->turn($retireRef, static function (SeamActor $a): SeamActor {
            $a->writeValue('gen-1-cached');

            return $a;
        });

        $retireHarness->seams->suspendOnce(Seams::CACHE_CLEAR_ACTOR);

        $retireSession = $retireHarness->session();
        $retireSession->spawn('retiring', static fn() => $retireHarness->deactivate($gen1));

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $retireSession->start('retiring')->suspension?->point);
        $abandonedRetire = $retireSession->abandon('retiring');
        $this->assertTrue($abandonedRetire->unwound);
        $this->assertNull($abandonedRetire->unwindError);

        $retireHarness->world->seedSidecarState($retireRef, 'value', 'from-sidecar-after-gen1');
        $this->assertSame(
            ['value' => 'gen-1-cached'],
            $retireHarness->world->persistedCache($retireKey)[SeamActorState::class]['data'],
        );

        $observedRetire = $retireHarness->turn($retireRef, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertSame(
            'from-sidecar-after-gen1',
            $observedRetire,
            'Generation 2 must clear gen-1 stale cache before constructing SeamCache',
        );
        $this->assertSame(2, $retireHarness->world->latestGeneration($retireKey));
        $this->assertCount(1, $retireHarness->world->cacheClears($retireKey));
        $retireHarness->assertReplacementIntegrity($retireRef);
        $retireHarness->assertQuiescence($retireRef);
    }

    public function testBoundedExplorerWithAbandonmentProvesCleanUnwindAndQuiescence(): void
    {
        $explorer = new ScheduleExplorer();
        $ref = new ActorReference('explore-abandon', 'SeamActor');

        $report = $explorer->explore(
            scenario: static function (ScheduleSession $session) use ($ref): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());
                $harness->seams->suspendAt(Seams::ACTOR_ON_ACTIVATION);

                $session->spawn('turn-A', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
                    $a->writeValue('from-A');
                }));

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($ref): void {
                $harness->assertQuiescence($ref);
            },
            preemptionBound: 1,
            allowAbandon: true,
        );

        $this->assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        $this->assertGreaterThanOrEqual(2, $report->schedulesExplored);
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

    public function testDeactivationWhoseCommitAndCacheClearBothFailReportsTheCommitError(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('commit-and-clear-fail', 'SeamActor');

        /** @var SeamActor $actor */
        $actor = $harness->turn($ref, static function (SeamActor $a): SeamActor {
            $a->writeValue('seed');

            return $a;
        });
        $harness->seams->before(Seams::ACTOR_ON_DEACTIVATION, static function () use ($actor): void {
            $actor->writeValue('written-while-deactivating');
        });
        $harness->seams->failOnce(Seams::TRANSPORT_COMMIT, new RuntimeException('commit boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('clear boom'));

        $error = null;
        try {
            $harness->deactivate($actor);
        } catch (RuntimeException $error) {
        }

        $this->assertSame('commit boom', $error?->getMessage());
        $harness->assertQuiescence($ref);
    }

    public function testFailedTurnWhoseRollbackAndCacheClearBothFailReportsTheTurnError(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('turn-and-clear-fail', 'SeamActor');

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $harness->seams->failOnce(Seams::CACHE_RESET, new RuntimeException('reset boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('clear boom'));

        $error = null;
        try {
            $harness->turn($ref, static function (SeamActor $actor): never {
                $actor->writeValue('uncommitted');
                throw new RuntimeException('turn boom');
            });
        } catch (RuntimeException $error) {
        }

        $this->assertSame('turn boom', $error?->getMessage());
        $this->assertSame(['value' => 'seed'], $harness->world->sidecarState(ActorWorld::keyOf($ref)));
        $harness->assertQuiescence($ref);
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

    public function testCancellationWhileClearingAfterAFailedTurnIsNotSwallowed(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('cancel-during-clear', 'SeamActor');

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $harness->seams->failOnce(Seams::CACHE_RESET, new RuntimeException('reset boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new \Dapr\Exceptions\TaskCancelled());

        $error = null;
        try {
            $harness->turn($ref, static function (SeamActor $actor): never {
                $actor->writeValue('uncommitted');
                throw new RuntimeException('turn boom');
            });
        } catch (\Throwable $error) {
        }

        $this->assertInstanceOf(\Dapr\Exceptions\TaskCancelled::class, $error);
        $harness->assertQuiescence($ref);
    }

    public function testCancellationWhileFlushingAfterACommitInvalidatesTheCacheAndIsThrown(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('cancel-during-flush', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $commitsBefore = count($harness->world->commits($key));
        $harness->seams->failOnce(Seams::CACHE_FLUSH, new \Dapr\Exceptions\TaskCancelled());

        $error = null;
        try {
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('committed');
            });
        } catch (\Throwable $error) {
        }

        $this->assertInstanceOf(\Dapr\Exceptions\TaskCancelled::class, $error);
        $this->assertCount($commitsBefore + 1, $harness->world->commits($key), 'Commit must be sent exactly once');
        $this->assertSame(['value' => 'committed'], $harness->world->sidecarState($key));
        $harness->assertQuiescence($ref);
    }

    public function testCancellationWhileRollingBackAFailedTurnIsNotSwallowed(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('cancel-during-rollback', 'SeamActor');

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('seed');
        });
        $harness->seams->failOnce(Seams::CACHE_RESET, new \Dapr\Exceptions\TaskCancelled());

        $error = null;
        try {
            $harness->turn($ref, static function (SeamActor $actor): never {
                $actor->writeValue('uncommitted');
                throw new RuntimeException('turn boom');
            });
        } catch (\Throwable $error) {
        }

        $this->assertInstanceOf(\Dapr\Exceptions\TaskCancelled::class, $error);
        $harness->assertQuiescence($ref);
    }

    public function testCancellationWhileClearingAfterAFailedEvictionHookIsNotSwallowed(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('cancel-during-evict', 'SeamActor');
        $harness->world->seedPersistedCache($ref, SeamActorState::class, ['value' => 'stale'], 0);
        $unheld = $harness->createUnheldActor('cancel-during-evict');
        $harness->seams->failOnce(Seams::ACTOR_ON_DEACTIVATION, new RuntimeException('hook boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new \Dapr\Exceptions\TaskCancelled());

        $error = null;
        try {
            $harness->deactivate($unheld, 'SeamActor');
        } catch (\Throwable $error) {
        }

        $this->assertInstanceOf(\Dapr\Exceptions\TaskCancelled::class, $error);
        $harness->assertQuiescence($ref);
    }

    public function testAbandonedFiberDuringCommitAndNestedRollbackUnwindsMarksDirtyAndNextTurnRecovers(): void
    {
        $commitHarness = ActorScheduleHarness::create();
        $commitRef = new ActorReference('abandoned-commit', 'SeamActor');
        $commitKey = ActorWorld::keyOf($commitRef);

        $commitHarness->turn($commitRef, static function (SeamActor $actor): void {
            $actor->writeValue('gen-1-cached');
        });

        $commitHarness->seams->suspendOnce(Seams::TRANSPORT_COMMIT);

        $commitSession = $commitHarness->session();
        $commitSession->spawn('committing', static fn(): mixed => $commitHarness->turn($commitRef, static function (SeamActor $actor): void {
            $actor->writeValue('in-flight-commit');
        }));

        $this->assertSame(Seams::TRANSPORT_COMMIT, $commitSession->start('committing')->suspension?->point);
        $abandonedCommit = $commitSession->abandon('committing');
        $this->assertTrue($abandonedCommit->unwound);
        $this->assertNull($abandonedCommit->unwindError);

        $commitHarness->world->seedSidecarState($commitRef, 'value', 'from-sidecar-after-commit-unwind');
        $hitsBeforeCommitRecovery = count($commitHarness->seams->hits());
        $observedCommit = $commitHarness->turn($commitRef, static fn(SeamActor $actor): ?string => $actor->readValue());

        $this->assertSame('from-sidecar-after-commit-unwind', $observedCommit);
        $this->assertSame(2, $commitHarness->world->latestGeneration($commitKey));
        $this->assertCount(1, $commitHarness->world->cacheClears($commitKey));
        $recoveryHits = array_slice($commitHarness->seams->hits(), $hitsBeforeCommitRecovery);
        $clearSeq = null;
        $stateConstructSeq = null;
        foreach ($recoveryHits as $hit) {
            if ($clearSeq === null && $hit['point'] === Seams::CACHE_CLEAR_ACTOR) {
                $clearSeq = $hit['seq'];
            }
            if (
                $stateConstructSeq === null
                && $hit['point'] === Seams::CACHE_CONSTRUCT
                && ($hit['context']['stateName'] ?? null) === SeamActorState::class
            ) {
                $stateConstructSeq = $hit['seq'];
            }
        }
        $this->assertIsInt($clearSeq);
        $this->assertIsInt($stateConstructSeq);
        $this->assertLessThan(
            $stateConstructSeq,
            $clearSeq,
            'Pre-activation clearActor() must run before resolveStates()',
        );
        $commitHarness->assertQuiescence($commitRef);

        $rbZeroHarness = ActorScheduleHarness::create();
        $rbZeroRef = new ActorReference('abandoned-nested-rb-zero', 'SeamActor');
        $rbZeroKey = ActorWorld::keyOf($rbZeroRef);

        $rbZeroHarness->turn($rbZeroRef, static function (SeamActor $actor): void {
            $actor->writeValue('gen-1-rb-cached');
        });

        $rbZeroHarness->seams->suspendOnce(Seams::LOAN);
        $rbZeroHarness->seams->suspendOnce(Seams::CACHE_RESET);

        $rbZeroSession = $rbZeroHarness->session();
        $rbZeroSession->spawn('outer-A', static fn(): mixed => $rbZeroHarness->turn($rbZeroRef, static function (SeamActor $actor) use (
            $rbZeroHarness,
        ): void {
            $actor->writeValue('outer-unwound');
            $rbZeroHarness->seams->point(Seams::LOAN);
        }));
        $rbZeroSession->spawn('nested-B', static fn(): mixed => $rbZeroHarness->turn($rbZeroRef, static function (SeamActor $actor): never {
            $actor->writeSecondary('nested-unwound');
            throw new RuntimeException('nested fail');
        }));

        $this->assertSame(Seams::LOAN, $rbZeroSession->start('outer-A')->suspension?->point);
        $this->assertSame(Seams::CACHE_RESET, $rbZeroSession->start('nested-B')->suspension?->point);

        $abandonedOuter = $rbZeroSession->abandon('outer-A');
        $this->assertTrue($abandonedOuter->unwound);
        $this->assertNull($abandonedOuter->unwindError);

        $abandonedNested = $rbZeroSession->abandon('nested-B');
        $this->assertTrue($abandonedNested->unwound);
        $this->assertNull($abandonedNested->unwindError);

        $rbZeroHarness->world->seedSidecarState($rbZeroRef, 'value', 'from-sidecar-after-rb-unwind');
        $observedRb = $rbZeroHarness->turn($rbZeroRef, static fn(SeamActor $actor): ?string => $actor->readValue());

        $this->assertSame('from-sidecar-after-rb-unwind', $observedRb);
        $this->assertSame(2, $rbZeroHarness->world->latestGeneration($rbZeroKey));
        $this->assertCount(1, $rbZeroHarness->world->cacheClears($rbZeroKey));
        $rbZeroHarness->assertQuiescence($rbZeroRef);

        $rbActiveHarness = ActorScheduleHarness::create();
        $rbActiveRef = new ActorReference('abandoned-nested-rb-active', 'SeamActor');
        $rbActiveKey = ActorWorld::keyOf($rbActiveRef);

        $rbActiveHarness->turn($rbActiveRef, static function (SeamActor $actor): void {
            $actor->writeValue('seed-rb-active');
        });

        $rbActiveHarness->seams->suspendOnce(Seams::LOAN);
        $rbActiveHarness->seams->suspendOnce(Seams::CACHE_RESET);

        $rbActiveSession = $rbActiveHarness->session();
        $rbActiveSession->spawn('outer-A', static fn(): mixed => $rbActiveHarness->turn($rbActiveRef, static function (SeamActor $actor) use (
            $rbActiveHarness,
        ): string {
            $actor->writeValue('outer-partial');
            $rbActiveHarness->seams->point(Seams::LOAN);

            return 'outer-return';
        }));
        $rbActiveSession->spawn('nested-B', static fn(): mixed => $rbActiveHarness->turn($rbActiveRef, static function (): never {
            throw new RuntimeException('nested fail');
        }));

        $this->assertSame(Seams::LOAN, $rbActiveSession->start('outer-A')->suspension?->point);
        $this->assertSame(Seams::CACHE_RESET, $rbActiveSession->start('nested-B')->suspension?->point);

        $abandonedRb = $rbActiveSession->abandon('nested-B');
        $this->assertTrue($abandonedRb->unwound);
        $this->assertNull($abandonedRb->unwindError);

        $doneOuter = $rbActiveSession->runToCompletion('outer-A');
        $this->assertTrue($doneOuter->threw(IllegalStateTransition::class));
        $this->assertSame(['value' => 'seed-rb-active'], $rbActiveHarness->world->sidecarState($rbActiveKey));
        $this->assertCount(1, $rbActiveHarness->world->cacheClears($rbActiveKey));
        $rbActiveHarness->assertQuiescence($rbActiveRef);
    }

    public function testPreActivationClearFailureOnDirtyKeyThrowsNotFoundKeepsDirtyAndRecoversOnRetry(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('dirty-clear-fail', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('stale-gen-1');
        });

        $harness->seams->failOnce(Seams::TRANSPORT_COMMIT, new RuntimeException('commit failed'));
        try {
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('failed-commit');
            });
            $this->fail('Expected failed commit to throw');
        } catch (RuntimeException) {
        }

        $harness->world->seedSidecarState($ref, 'value', 'fresh-sidecar');
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('clear store down'));
        $hitsBeforeFail = count($harness->seams->hits());
        $failure = null;
        try {
            $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());
        } catch (NotFound $failure) {
        }

        $this->assertInstanceOf(NotFound::class, $failure);
        $this->assertSame('clear store down', $failure->getPrevious()?->getMessage());
        $this->assertSame(
            1,
            $harness->world->latestGeneration($key),
            'Failed pre-activation clear must not construct actor',
        );
        $failedHits = array_slice($harness->seams->hits(), $hitsBeforeFail);
        $this->assertContains(Seams::CACHE_CLEAR_ACTOR, array_column($failedHits, 'point'));
        $stateConstructsDuringFail = array_filter(
            $failedHits,
            static fn(array $hit): bool => (
                $hit['point'] === Seams::CACHE_CONSTRUCT
                && ($hit['context']['stateName'] ?? null) === SeamActorState::class
            ),
        );
        $this->assertSame([], $stateConstructsDuringFail, 'resolveStates() must not run when clearActor() throws');
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        $hitsBeforeRetry = count($harness->seams->hits());
        $observed = $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());

        $this->assertSame('fresh-sidecar', $observed);
        $this->assertSame(2, $harness->world->latestGeneration($key));
        $retryHits = array_slice($harness->seams->hits(), $hitsBeforeRetry);
        $clearSeq = null;
        $stateConstructSeq = null;
        foreach ($retryHits as $hit) {
            if ($clearSeq === null && $hit['point'] === Seams::CACHE_CLEAR_ACTOR) {
                $clearSeq = $hit['seq'];
            }
            if (
                $stateConstructSeq === null
                && $hit['point'] === Seams::CACHE_CONSTRUCT
                && ($hit['context']['stateName'] ?? null) === SeamActorState::class
            ) {
                $stateConstructSeq = $hit['seq'];
            }
        }
        $this->assertIsInt($clearSeq);
        $this->assertIsInt($stateConstructSeq);
        $this->assertLessThan(
            $stateConstructSeq,
            $clearSeq,
            'Retry must still clear stale cache before resolveStates()',
        );
        $harness->assertQuiescence($ref);
    }

    public function testPostCommitCacheFlushAndInvalidationFailuresMarkLedgerDirtyWithoutResendingCommit(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('r1-drop-flush-fail', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('stale-gen-1');
        });
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        $harness->seams->failOnce(Seams::CACHE_FLUSH, new RuntimeException('initial flush failed'));
        $harness->seams->failOnce(Seams::CACHE_FLUSH, new RuntimeException('invalidation flush failed'));

        $commitsBefore = count($harness->world->commits($key));
        $result = $harness->turn($ref, static function (SeamActor $outer) use ($harness, $ref): string {
            try {
                $harness->turn($ref, static function (): never {
                    throw new RuntimeException('nested fail raises retention to Drop');
                });
            } catch (RuntimeException) {
            }
            $outer->writeValue('committed-gen-1');

            return 'committed-ok';
        });

        $this->assertSame('committed-ok', $result);
        $this->assertCount($commitsBefore + 1, $harness->world->commits($key), 'Sidecar commit must not be resent');
        $this->assertSame(['value' => 'committed-gen-1'], $harness->world->sidecarState($key));
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        $observed = $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertSame('committed-gen-1', $observed);
        $this->assertSame(2, $harness->world->latestGeneration($key));
        $this->assertCount(1, $harness->world->cacheClears($key));

        $harness->seams->failOnce(Seams::CACHE_FLUSH, new RuntimeException('keep flush 1 failed'));
        $harness->seams->failOnce(Seams::CACHE_FLUSH, new RuntimeException('keep flush 2 failed'));

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('committed-gen-2');
        });
        $this->assertSame(['value' => 'committed-gen-2'], $harness->world->sidecarState($key));

        try {
            $harness->turn($ref, static function (): never {
                throw new RuntimeException('drop gen 2 without Clearing');
            });
        } catch (RuntimeException) {
        }

        $clearsBeforeGen3 = count($harness->world->cacheClears($key));
        $observedGen3 = $harness->turn($ref, static function (SeamActor $actor): ?string {
            $read = $actor->readValue();
            $actor->writeValue('verified-gen-3');

            return $read;
        });
        $this->assertSame('committed-gen-2', $observedGen3);
        $this->assertSame(3, $harness->world->latestGeneration($key));
        $this->assertCount($clearsBeforeGen3 + 1, $harness->world->cacheClears($key));
        $harness->assertNoLostWrites();
        $harness->assertQuiescence($ref);
    }

    public function testUnheldCollisionDuringSuspendedPreActivationClearDoesNotTriggerSecondClearOrConsumeDirtyMarkWhenPreClearFails(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('r4-preclear-collision', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('stale-gen-1');
        });

        $harness->seams->failOnce(Seams::TRANSPORT_COMMIT, new RuntimeException('commit failed'));
        try {
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('uncommitted');
            });
        } catch (RuntimeException) {
        }

        $harness->world->seedSidecarState($ref, 'value', 'authoritative-sidecar');
        $unheld = $harness->createUnheldActor('r4-preclear-collision');

        $harness->seams->suspendOnce(Seams::CACHE_CLEAR_ACTOR);
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('pre-activation clear failed'));

        $session = $harness->session();
        $session->spawn('dirty-activation', static fn(): mixed => $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue()));
        $session->spawn('unheld-collision', static fn() => $harness->deactivate($unheld, 'SeamActor'));

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $session->start('dirty-activation')->suspension?->point);

        $this->assertTrue($session->runToCompletion('unheld-collision')->returned());

        $actDone = $session->runToCompletion('dirty-activation');
        $this->assertTrue($actDone->threw(NotFound::class));
        $this->assertCount(
            1,
            $harness->world->cacheClears($key),
            'Only the failed pre-activation clear should run',
        );
        $this->assertFalse($harness->world->cacheClears($key)[0]['succeeded']);
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
            'Stale cache should remain on disk after pre-activation clear fails',
        );

        $observed = $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertSame('authoritative-sidecar', $observed);
        $this->assertCount(2, $harness->world->cacheClears($key));
        $this->assertTrue($harness->world->cacheClears($key)[1]['succeeded']);
        $harness->assertQuiescence($ref);
    }

}
