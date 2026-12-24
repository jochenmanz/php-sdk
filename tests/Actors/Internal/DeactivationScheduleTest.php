<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\SeamActorState;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DeactivationScheduleTest extends TestCase
{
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

    public function testAFailedDeactivationReportsWhatTheActorThrewNotTheCacheThatFailedToo(): void
    {
        $harness = ActorScheduleHarness::create();
        $unheld = $harness->createUnheldActor('two-failures');
        $harness->seams->failOnce(Seams::ACTOR_ON_DEACTIVATION, new RuntimeException('hook boom'));
        $harness->seams->failOnce(Seams::CACHE_CLEAR_ACTOR, new RuntimeException('disk full'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('hook boom');
        $harness->deactivate($unheld, 'SeamActor');
    }
}
