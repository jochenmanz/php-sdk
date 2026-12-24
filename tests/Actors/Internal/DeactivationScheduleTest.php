<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorScheduleHarness;
use Dapr\Tests\Mocks\ScheduleExplorer;
use PHPUnit\Framework\TestCase;

final class DeactivationScheduleTest extends TestCase
{
    public function testOverlappingDeactivationsLoseNoWriteAndLeaveTheNextActivationAlone(): void
    {
        $reference = new ActorReference('deactivated', 'SeamActor');
        $report = new ScheduleExplorer()->explore(
            scenario: static function (ScheduleSession $session) use ($reference): ActorScheduleHarness {
                $harness = ActorScheduleHarness::create();
                $session->onFiberUnwound($harness->bindUnwindHandler());
                /** @var SeamActor $first */
                $first = $harness->turn($reference, static function (SeamActor $actor): SeamActor {
                    $actor->writeValue('first');

                    return $actor;
                });
                $harness->seams->suspendAt(Seams::ACTOR_ON_DEACTIVATION, Seams::TRANSPORT_COMMIT);
                foreach (['deactivation-1', 'deactivation-2'] as $name) {
                    $session->spawn($name, static fn() => $harness->deactivate($first));
                }
                $session->spawn('turn', static fn(): mixed => $harness->turn(
                    $reference,
                    static fn(SeamActor $actor) => $actor->writeValue('second'),
                ));

                return $harness;
            },
            properties: static function (ActorScheduleHarness $harness) use ($reference): void {
                $generations = array_column($harness->world->hooks('onDeactivation'), 'generation');
                self::assertNotContains(2, $generations, 'only the first activation is deactivated');
                $harness->assertNoLostWrites();
                $harness->assertRefusalPurity();
                $harness->assertQuiescence($reference);
            },
            preemptionBound: 2,
        );

        self::assertTrue($report->passed(), $report->firstFailure()?->describe() ?? '');
        self::assertGreaterThan(5, $report->schedulesExplored);
    }
}
