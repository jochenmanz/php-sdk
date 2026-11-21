<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Mocks\ActorSchedule\ActorWorld;
use Dapr\Mocks\ActorSchedule\BrokenGuardMode;
use Dapr\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Mocks\ActorSchedule\SeamActor;
use Dapr\Mocks\ActorSchedule\SeamActorState;
use Dapr\Mocks\ActorSchedule\Seams;
use Dapr\Mocks\ActorScheduleHarness;
use Dapr\Mocks\ScheduleExplorer;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * Spec 020 deterministic Fiber schedule harness tests: verifies KeyLedger-backed ActorRuntime invariants
 * (settlement admission, nested rollback exclusivity, D3 single hook, D4 Evicting exclusivity and deferred clear,
 * Fiber-unwind recovery & dirty-key pre-activation cache clearing) plus broken-guard mutation checks.
 */
final class ActorScheduleHarnessTest extends TestCase
{
    // -------------------------------------------------------------------------
    // 1. Outermost settlement, overlapping deactivation (D3), unheld eviction (D4)
    // -------------------------------------------------------------------------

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

        // Turn B writes state and suspends mid-commit inside SidecarTransport.
        $stepB = $session->start('turn-B');
        $this->assertTrue($stepB->isSuspended());
        $this->assertSame(Seams::TRANSPORT_COMMIT, $stepB->suspension?->point);

        // Turn C arrives during outermost commit settlement and is refused with ActorBusy before mutating state.
        $stepC = $session->runToCompletion('turn-C');
        $this->assertTrue($stepC->threw(ActorBusy::class));

        // Turn B resumes and commits cleanly.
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

        // Activate generation 1 and commit state so persisted cache has data.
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

        // D3: Deact-1 claims the single onDeactivation() hook for generation 1 and suspends.
        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-1')->suspension?->point);

        // D3: Overlapping deact-2 enters as a nested turn, skips the already-claimed hook, and returns cleanly.
        $done2 = $session->runToCompletion('deact-2');
        $this->assertTrue($done2->returned());

        // Deact-1 resumes from hook, commits, and suspends inside Clearing (clearActor()).
        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $session->resume('deact-1')->suspension?->point);

        // Deact-3 arrives while generation 1 is in exclusive Clearing and is refused with ActorBusy.
        $this->assertTrue($session->runToCompletion('deact-3')->threw(ActorBusy::class));

        // Deact-1 completes its clearing.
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

        // D4: Deact-1 claims exclusive Evicting on the vacant key and suspends inside onDeactivation().
        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-1')->suspension?->point);

        // D4: Concurrent unheld deactivation and turn are both refused with ActorBusy while Evicting holds the key.
        $this->assertTrue($session->runToCompletion('deact-2')->threw(ActorBusy::class));
        $this->assertTrue($session->runToCompletion('turn-during-evict')->threw(ActorBusy::class));

        // Deact-1 resumes into clearActor() and completes clearing.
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
        // Case A: held generation 1 deactivated concurrently; deact-2 skips hook (D3), deact-1 clears once,
        // and replacement generation 2 activates cleanly afterwards without interference.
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

        // Case B: live replacement generation 1 is already active when an unheld deactivation arrives (D4):
        // the unheld hook runs, a warning is logged, and the live activation's cache is left untouched.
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

        // Replacement activation begins first and suspends inside onActivation().
        $this->assertSame(Seams::ACTOR_ON_ACTIVATION, $session->start('failing-activation')->suspension?->point);

        // D4: Unheld deactivation arrives while the key is Activating -> defers cache clearing to Activating.
        $this->assertTrue($session->runToCompletion('deact-unheld')->returned());
        $this->assertCount(0, $harness->world->cacheClears($key));

        // Activation resumes and fails -> clears deferred cache exactly once.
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

    public function testAllCollaborationSeamDoublesSupportControlledSuspension(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('seams-1', 'SeamActor');

        $harness->seams->suspendAt(
            Seams::FACTORY_MAKE,
            Seams::CACHE_CONSTRUCT,
            Seams::CACHE_SET,
            Seams::CACHE_FLUSH,
            Seams::CACHE_RESET,
            Seams::CACHE_CLEAR_ACTOR,
            Seams::ACTOR_ON_ACTIVATION,
            Seams::ACTOR_ON_DEACTIVATION,
            Seams::ACTOR_GET_ID,
            Seams::ACTOR_GET_TYPE,
            Seams::TRANSPORT_COMMIT,
            Seams::LOGGER_LOG,
        );

        $seenPoints = [];
        $session = $harness->session();
        $session->spawn('exercise', static function () use ($harness, $ref): void {
            // 1. Activate, write, commit, flush, log
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('v1');
            });

            // 2. Trigger rollback (cache.reset) on a failing turn
            try {
                $harness->turn($ref, static function (SeamActor $actor): void {
                    $actor->writeSecondary('will-rollback');
                    throw new RuntimeException('trigger rollback');
                });
            } catch (RuntimeException) {
            }

            // 3. Deactivate an unheld actor (exercises getId, getType, onDeactivation, clearActor)
            $unheld = $harness->createUnheldActor('seams-1');
            $harness->deactivate($unheld);
        });

        while ($session->isRunnable('exercise')) {
            $step = $session->step('exercise');
            if ($step->isSuspended() && $step->suspension !== null) {
                $seenPoints[$step->suspension->point] = true;
            }
        }

        foreach ([
            Seams::FACTORY_MAKE,
            Seams::CACHE_CONSTRUCT,
            Seams::CACHE_SET,
            Seams::CACHE_FLUSH,
            Seams::CACHE_RESET,
            Seams::CACHE_CLEAR_ACTOR,
            Seams::ACTOR_ON_ACTIVATION,
            Seams::ACTOR_ON_DEACTIVATION,
            Seams::ACTOR_GET_ID,
            Seams::ACTOR_GET_TYPE,
            Seams::TRANSPORT_COMMIT,
            Seams::LOGGER_LOG,
        ] as $expectedPoint) {
            $this->assertArrayHasKey($expectedPoint, $seenPoints, "Expected seam '{$expectedPoint}' to suspend");
        }
    }

    // -------------------------------------------------------------------------
    // 2. Closed concurrency & abandonment gaps (verified against KeyLedger)
    // -------------------------------------------------------------------------

    public function testNestedRollbackSuspensionRefusesConcurrentTurnAndPreventsLostWrite(): void
    {
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('rollback-gap', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        // Pre-activate so outer turn A enters an existing activation cleanly.
        $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('initial');
        });

        $harness->seams->suspendOnce(Seams::CACHE_RESET);

        $session = $harness->session();

        // Outer turn A pauses inside its loan while nested turn B runs and throws, then writes after recovery.
        $session->spawn('outer-A', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor) use (
            $harness,
        ): string {
            $harness->seams->point(Seams::LOAN, ['phase' => 'outer-waiting-for-nested']);
            $actor->writeValue('outer-after-rollback');

            return 'outer-completed';
        }));

        // Nested turn B throws -> KeyLedger enters exclusive RollingBackNested and suspends in CacheInterface::reset().
        $session->spawn('nested-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): never {
            $actor->writeValue('nested-failing');
            throw new RuntimeException('nested boom');
        }));

        // Concurrent Fiber C arrives while nested-B is suspended inside CacheInterface::reset().
        $session->spawn('concurrent-C', static fn(): mixed => $harness->turn($ref, static function (SeamActor $actor): string {
            $actor->writeSecondary('from-C');

            return 'c-succeeded';
        }));

        $harness->seams->suspendOnce(Seams::LOAN);

        // 1. Outer turn A enters (turns = 1) and suspends inside loan.
        $this->assertSame(Seams::LOAN, $session->start('outer-A')->suspension?->point);

        // 2. Nested turn B enters (turns = 2), throws, transitions to exclusive RollingBackNested (turns = 1),
        //    and suspends inside CacheInterface::reset().
        $stepB = $session->start('nested-B');
        $this->assertTrue($stepB->isSuspended());
        $this->assertSame(Seams::CACHE_RESET, $stepB->suspension?->point);

        // 3. RollingBackNested refuses concurrent Fiber C with ActorBusy before it can mutate state.
        $stepC = $session->runToCompletion('concurrent-C');
        $this->assertTrue($stepC->threw(ActorBusy::class));

        // 4. Nested turn B resumes from CacheInterface::reset(), returns slot to Active(Drop), and rethrows.
        $doneB = $session->runToCompletion('nested-B');
        $this->assertTrue($doneB->threw(RuntimeException::class));

        // 5. Outer turn A resumes, writes post-rollback state, commits cleanly, and drops the activation (T16).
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

        // Destroy/unwind the suspended Fiber mid-activation: unwindActivation() releases the slot synchronously.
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

        // Abandon the active turn Fiber: unwindTurn() vacates the slot and marks the key dirty without suspending.
        $abandoned = $session->abandon('abandoned-turn');
        $this->assertTrue($abandoned->unwound);
        $this->assertNull($abandoned->unwindError);

        // Next turn re-activates generation 2 with clearFirst=true, clears stale cache before resolveStates(),
        // and commits cleanly to the sidecar.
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
        // Part A: abandoning a Fiber during Evicting clearActor() marks the key dirty so the next activation
        // runs pre-activation clearActor() BEFORE resolveStates() constructs SeamCache.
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

        // Interrupted clearActor() left stale cache on disk until the next activation's pre-activation clear wipes it.
        $this->assertSame(
            ['value' => 'stale-vacant'],
            $vacantHarness->world->persistedCache($vacantKey)[SeamActorState::class]['data'],
        );

        $observedVacant = $vacantHarness->turn($vacantRef, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertNull($observedVacant, 'Pre-activation clearActor() must wipe stale cache before resolveStates()');
        $this->assertCount(1, $vacantHarness->world->cacheClears($vacantKey));
        $vacantHarness->assertReplacementIntegrity($vacantRef);
        $vacantHarness->assertQuiescence($vacantRef);

        // Part B: abandoning a Fiber during Clearing clearActor() marks the key dirty so generation 2 wipes
        // generation 1's stale persisted cache before resolveStates() reads it.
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

        // Simulate authoritative sidecar moving ahead while gen-1's stale cache file remained on disk.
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

        // 1. Outer turn A enters and suspends inside its loan.
        $this->assertSame(Seams::LOAN, $session->start('outer-A')->suspension?->point);

        // 2. Nested turn B throws -> enters exclusive RollingBackNested and suspends inside CacheInterface::reset().
        $this->assertSame(Seams::CACHE_RESET, $session->start('nested-B')->suspension?->point);

        // 3. While nested-B is still suspended in CACHE_RESET, outer-A returns from its loan -> leaveReturnedTurn()
        //    receives PoisonedTurn and throws IllegalStateTransition without committing.
        $doneA = $session->runToCompletion('outer-A');
        $this->assertTrue($doneA->threw(IllegalStateTransition::class));
        $this->assertCount($commitsBefore, $harness->world->commits($key), 'poisoned outer turn must not commit');

        // 4. Nested-B resumes from CACHE_RESET -> finishNestedRollback() sees turns === 0 and returns deferred
        //    SettleTicket(RollBack, Poison), running rollback + clearActor() before rethrowing its RuntimeException.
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
        // Case 2a: nested turn is abandoned inside its loan (poisons slot), then outer turn returns normally ->
        // leaveReturnedTurn() gets SettleTicket(RollBack, Poison), rolls back, clears cache, and throws.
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
        $this->assertCount($commitsBeforeA, $abandonHarness->world->commits($keyA), 'outer turn must never commit');
        $this->assertSame(['value' => 'seed-a'], $abandonHarness->world->sidecarState($keyA));
        $this->assertCount(1, $abandonHarness->world->cacheClears($keyA));
        $this->assertSame([], $abandonHarness->world->persistedCache($keyA));
        $abandonHarness->assertNoLostWrites();
        $abandonHarness->assertQuiescence($refA);

        // Case 2b: outer turn catches exception from nested turn whose CacheInterface::reset() threw
        // (finishNestedRollback(ok: false) raises Retention::Poison), then outer turn returns normally ->
        // outer rolls back, clears cache, and throws IllegalStateTransition.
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
            'poisoned outer turn must not commit',
        );
        $this->assertSame(['value' => 'seed-b'], $resetHarness->world->sidecarState($keyB));
        $this->assertCount(1, $resetHarness->world->cacheClears($keyB));
        $this->assertSame([], $resetHarness->world->persistedCache($keyB));
        $resetHarness->assertNoLostWrites();
        $resetHarness->assertQuiescence($refB);
    }

    public function testAbandonedFiberDuringCommitAndNestedRollbackUnwindsMarksDirtyAndNextTurnRecovers(): void
    {
        // Part A: abandoning a Fiber suspended in Seams::TRANSPORT_COMMIT during outermost commit unwinds
        // synchronously via unwindSettle(), marks the key dirty, and the next turn clears stale cache before resolveStates().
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
            'pre-activation clearActor() must run before resolveStates()',
        );
        $commitHarness->assertQuiescence($commitRef);

        // Part B: abandoning a Fiber suspended in Seams::CACHE_RESET during nested rollback after the outer turn
        // already unwound (turns === 0) vacates via unwindNestedRollback() and marks the key dirty.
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

        // Part C: abandoning a Fiber suspended in Seams::CACHE_RESET while an outer turn still runs restores
        // Active(turns: 1, Poison) and marks dirty; when the outer turn returns, it rolls back, clears, and throws.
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

        // 1. Activate gen 1 and populate persisted cache.
        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('stale-gen-1');
        });

        // 2. Fail a commit so the key vacates and is marked dirty with stale cache still persisted.
        $harness->seams->failOnce(Seams::TRANSPORT_COMMIT, new RuntimeException('commit failed'));
        try {
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('failed-commit');
            });
            $this->fail('Expected failed commit to throw');
        } catch (RuntimeException) {
        }

        // Advance authoritative sidecar state while stale gen-1 cache remains persisted.
        $harness->world->seedSidecarState($ref, 'value', 'fresh-sidecar');
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        // 3. Inject failure on pre-activation clearActor(): must throw NotFound, skip resolveStates(), and stay dirty.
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
            'failed pre-activation clear must not construct actor',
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

        // 4. Subsequent activation (once clearActor() succeeds) must still run clearActor() before resolveStates().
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
            'retry must still clear stale cache before resolveStates()',
        );
        $harness->assertQuiescence($ref);
    }

    public function testPostCommitCacheFlushAndInvalidationFailuresMarkLedgerDirtyWithoutResendingCommit(): void
    {
        // R1 Case A: surviving outer turn after nested rollback (Retention::Drop) commits to sidecar,
        // but both initial flushCache() and invalidation flushCache() fail. The turn still succeeds without
        // resending the commit, vacates the slot, marks the key dirty, and the next activation runs clearActor()
        // before resolveStates() so stale gen-1 cache is wiped.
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

        // Fail both the initial post-commit flush and the invalidation flush.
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
        $this->assertCount($commitsBefore + 1, $harness->world->commits($key), 'sidecar commit must not be resent');
        $this->assertSame(['value' => 'committed-gen-1'], $harness->world->sidecarState($key));
        // Stale gen-1 cache remained persisted because both flushes failed.
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
        );

        // Next turn activates generation 2 with clearFirst=true, wiping stale cache before resolveStates().
        $observed = $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertSame('committed-gen-1', $observed);
        $this->assertSame(2, $harness->world->latestGeneration($key));
        $this->assertCount(1, $harness->world->cacheClears($key));

        // R1 Case B: regular turn (Retention::Keep) where both flushes fail marks the key dirty;
        // if a subsequent turn fails and rolls back (vacating with Retention::Drop), the dirty mark persists
        // and generation 3 clears the stale cache before reading.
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
        // R4: Dirty key starts activation (clearFirst=true) and suspends in pre-activation clearActor().
        // While suspended, an unheld deactivation for the same key collides (setting deferredClear=true).
        // The pre-activation clearActor() then throws: failActivation() must NOT issue a second ClearTicket
        // and must leave the key dirty for the next activation.
        $harness = ActorScheduleHarness::create();
        $ref = new ActorReference('r4-preclear-collision', 'SeamActor');
        $key = ActorWorld::keyOf($ref);

        $harness->turn($ref, static function (SeamActor $actor): void {
            $actor->writeValue('stale-gen-1');
        });

        // Mark key dirty via a failed commit.
        $harness->seams->failOnce(Seams::TRANSPORT_COMMIT, new RuntimeException('commit failed'));
        try {
            $harness->turn($ref, static function (SeamActor $actor): void {
                $actor->writeValue('uncommitted');
            });
        } catch (RuntimeException) {
        }

        $harness->world->seedSidecarState($ref, 'value', 'authoritative-sidecar');
        $unheld = $harness->createUnheldActor('r4-preclear-collision');

        // Pre-activation clear suspends and then throws on resume.
        $harness->seams->suspendOnce(Seams::CACHE_CLEAR_ACTOR);
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('pre-activation clear failed'));

        $session = $harness->session();
        $session->spawn('dirty-activation', static fn(): mixed => $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue()));
        $session->spawn('unheld-collision', static fn() => $harness->deactivate($unheld, 'SeamActor'));

        $this->assertSame(Seams::CACHE_CLEAR_ACTOR, $session->start('dirty-activation')->suspension?->point);

        // Unheld deactivation collides while pre-activation clearActor() is suspended.
        $this->assertTrue($session->runToCompletion('unheld-collision')->returned());

        // Pre-activation clearActor() resumes and throws -> activation fails with NotFound without a second clear attempt.
        $actDone = $session->runToCompletion('dirty-activation');
        $this->assertTrue($actDone->threw(NotFound::class));
        $this->assertCount(
            1,
            $harness->world->cacheClears($key),
            'only the 1 failed pre-activation clear ran; no second clear was issued',
        );
        $this->assertFalse($harness->world->cacheClears($key)[0]['succeeded']);
        $this->assertSame(
            ['value' => 'stale-gen-1'],
            $harness->world->persistedCache($key)[SeamActorState::class]['data'],
            'stale cache still present on disk because pre-activation clear failed and no second clear ran',
        );

        // Next turn still sees the dirty mark, runs pre-activation clearActor() before resolveStates(), and reads fresh state.
        $observed = $harness->turn($ref, static fn(SeamActor $actor): ?string => $actor->readValue());
        $this->assertSame('authoritative-sidecar', $observed);
        $this->assertCount(2, $harness->world->cacheClears($key));
        $this->assertTrue($harness->world->cacheClears($key)[1]['succeeded']);
        $harness->assertQuiescence($ref);
    }

    // -------------------------------------------------------------------------
    // 3. Broken-guard detection (mutation checks required by Spec 020 Step 1)
    // -------------------------------------------------------------------------

    public function testBrokenGuardDetectionCatchesBypassedSettlementAdmissionWithNoLostWrites(): void
    {
        $harness = ActorScheduleHarness::create(BrokenGuardMode::BypassSettlementAdmission);
        $ref = new ActorReference('mut-r15', 'SeamActor');

        $harness->seams->suspendOnce(Seams::TRANSPORT_COMMIT);

        $session = $harness->session();
        $session->spawn('turn-B', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('from-B');
        }));
        $session->spawn('turn-C', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeSecondary('from-C');
        }));

        // Turn B suspends mid-commit; broken guard lets Turn C write to shared ActorState and return success;
        // Turn B resumes and resets ActorState::$transaction, silently discarding C's write.
        $this->assertSame(Seams::TRANSPORT_COMMIT, $session->start('turn-B')->suspension?->point);
        $this->assertTrue($session->runToCompletion('turn-C')->returned());
        $this->assertTrue($session->runToCompletion('turn-B')->returned());

        try {
            $harness->assertNoLostWrites();
            $this->fail('Broken settlement guard must trigger NoLostWrite diagnostic');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('NoLostWrite', $failure->getMessage());
            $this->assertStringContainsString('turn-C', $failure->getMessage());
            $this->assertStringContainsString('from-C', $failure->getMessage());
        }

        // Also prove bounded ScheduleExplorer detects the broken guard automatically.
        $explorer = new ScheduleExplorer();
        $report = $explorer->explore(
            scenario: static function (ScheduleSession $session) use ($ref): ActorScheduleHarness {
                $mutHarness = ActorScheduleHarness::create(BrokenGuardMode::BypassSettlementAdmission);
                $session->onFiberUnwound($mutHarness->bindUnwindHandler());
                $mutHarness->seams->suspendAt(Seams::TRANSPORT_COMMIT);

                $session->spawn('turn-B', static fn(): mixed => $mutHarness->turn($ref, static function (SeamActor $a): void {
                    $a->writeValue('from-B');
                }));
                $session->spawn('turn-C', static fn(): mixed => $mutHarness->turn($ref, static function (SeamActor $a): void {
                    $a->writeSecondary('from-C');
                }));

                return $mutHarness;
            },
            properties: static function (ActorScheduleHarness $mutHarness): void {
                $mutHarness->assertNoLostWrites();
            },
            preemptionBound: 2,
        );

        $this->assertFalse($report->passed());
        $this->assertStringContainsString('NoLostWrite', $report->firstFailure()?->error->getMessage() ?? '');
    }

    public function testBrokenGuardDetectionCatchesSkippedPendingClaimWithOneClearing(): void
    {
        $harness = ActorScheduleHarness::create(BrokenGuardMode::SkipPendingClaim);
        $ref = new ActorReference('mut-r17', 'SeamActor');

        /** @var SeamActor $gen1 */
        $gen1 = $harness->turn($ref, static function (SeamActor $a): SeamActor {
            $a->writeValue('gen-1');

            return $a;
        });

        $harness->seams->suspendAt(Seams::ACTOR_ON_DEACTIVATION);

        $session = $harness->session();
        $session->spawn('deact-1', static fn() => $harness->deactivate($gen1));
        $session->spawn('deact-2', static fn() => $harness->deactivate($gen1));

        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-1')->suspension?->point);

        // Deact-2 overlaps deact-1 and (via broken guard) clears the cache without owning Clearing;
        // deact-1 then resumes and clears the same generation a second time.
        $this->assertTrue($session->runToCompletion('deact-2')->returned());
        $this->assertTrue($session->runToCompletion('deact-1')->returned());

        try {
            $harness->assertSingleClearing($ref);
            $this->fail('Broken single-clearing guard must trigger OneClearing diagnostic');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('OneClearing', $failure->getMessage());
            $this->assertStringContainsString('Duplicate cache clearing', $failure->getMessage());
            $this->assertStringContainsString('deact-1', $failure->getMessage());
            $this->assertStringContainsString('deact-2', $failure->getMessage());
        }
    }

    public function testBrokenGuardDetectionCatchesMissingReplacementGuardWithReplacementIntegrity(): void
    {
        $harness = ActorScheduleHarness::create(BrokenGuardMode::ClearDespiteReplacement);
        $ref = new ActorReference('mut-r24', 'SeamActor');

        $unheld = $harness->createUnheldActor('mut-r24');
        $harness->seams->suspendOnce(Seams::ACTOR_ON_DEACTIVATION);

        $session = $harness->session();
        $session->spawn('replacement', static fn(): mixed => $harness->turn($ref, static function (SeamActor $a): void {
            $a->writeValue('replacement-data');
        }));
        $session->spawn('deact-stale', static fn() => $harness->deactivate($unheld, 'SeamActor'));

        // Replacement generation 1 activates and flushes its cache; stale unheld deactivation then runs
        // and (via broken guard) clears the replacement's cache.
        $this->assertTrue($session->runToCompletion('replacement')->returned());
        $this->assertSame(Seams::ACTOR_ON_DEACTIVATION, $session->start('deact-stale')->suspension?->point);
        $this->assertTrue($session->runToCompletion('deact-stale')->returned());

        try {
            $harness->assertReplacementIntegrity($ref);
            $this->fail('Broken replacement guard must trigger ReplacementIntegrity diagnostic');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('ReplacementIntegrity', $failure->getMessage());
            $this->assertStringContainsString('deact-stale', $failure->getMessage());
            $this->assertStringContainsString('newer generation 1', $failure->getMessage());
        }
    }
}
