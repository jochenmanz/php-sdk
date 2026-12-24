<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\SeamActorState;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CommitScheduleTest extends TestCase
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
}
