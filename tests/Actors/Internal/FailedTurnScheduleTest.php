<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\SeamActorState;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FailedTurnScheduleTest extends TestCase
{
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
}
