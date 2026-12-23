<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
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

final class AbandonedTurnScheduleTest extends TestCase
{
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
}
