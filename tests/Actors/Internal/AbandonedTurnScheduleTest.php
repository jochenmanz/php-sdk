<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PHP destroys the fiber of a turn, for example because a host loop stops, wherever the turn waits. */
final class AbandonedTurnScheduleTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function waits(): iterable
    {
        yield 'creating the actor' => [Seams::FACTORY_MAKE];
        yield 'onActivation()' => [Seams::ACTOR_ON_ACTIVATION];
        yield 'loading the state' => [Seams::STATE_HYDRATE];
        yield 'the call' => [Seams::LOAN];
        yield 'the commit' => [Seams::TRANSPORT_COMMIT];
        yield 'onDeactivation()' => [Seams::ACTOR_ON_DEACTIVATION];
    }

    #[DataProvider('waits')]
    public function testTheActorStaysUsable(string $wait): void
    {
        $reference = new ActorReference('abandoned', 'SeamActor');
        $report = new ScheduleExplorer()->explore(
            scenario: static function (ScheduleSession $session) use ($reference, $wait): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());
                $harness->world->seedSidecarState($reference, 'value', ['text' => 'seed']);
                $harness->seams->suspendAt($wait);
                $session->spawn('turn', static fn(): mixed => $harness->turn(
                    $reference,
                    static function (SeamActor $actor) use ($harness): void {
                        $actor->writeValue('changed');
                        $harness->seams->point(Seams::LOAN);
                        $harness->deactivate($actor);
                    },
                ));

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($reference): void {
                $harness->assertNoLostWrites();
                $harness->assertQuiescence($reference);
            },
            preemptionBound: 1,
            allowAbandon: true,
        );

        self::assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        self::assertGreaterThanOrEqual(2, $report->schedulesExplored);
    }
}
