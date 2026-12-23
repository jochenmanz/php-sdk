<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\JobFailurePolicy;
use Dapr\Testing\FakeSidecar;
use DateInterval;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Dapr reads the failure policy of a reminder only over gRPC.
 */
class ReminderFailurePolicyTest extends TestCase
{
    private const string REGISTER = 'dapr.proto.runtime.v1.Dapr/RegisterActorReminder';

    public function testThePolicyTravelsWithEverythingElse(): void
    {
        $sent = self::register(JobFailurePolicy::constant('1.5s', 10));

        self::assertSame([
            'actor_type' => 'Cart',
            'actor_id' => 'c-1',
            'name' => 'expire',
            'due_time' => '0h0m5s0us',
            'period' => 'R3/P0Y0M0DT0H1M0S',
            'data' => '{"reason":"idle"}',
            'failure_policy' => ['constant' => ['interval' => ['seconds' => 1, 'nanos' => 500_000_000], 'max_retries' => 10]],
        ], $sent);
    }

    public function testAFailedReminderIsDropped(): void
    {
        self::assertSame(['drop' => []], self::register(JobFailurePolicy::drop())['failure_policy']);
    }

    #[TestWith(['1m'])]
    #[TestWith(['-1s'])]
    public function testAnUnreadableIntervalIsRejected(string $interval): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::register(JobFailurePolicy::constant($interval));
    }

    /**
     * @return array<string, mixed>
     */
    private static function register(JobFailurePolicy $policy): array
    {
        $sidecar = new FakeSidecar();
        $sidecar->respondToRpc(self::REGISTER, []);
        $sidecar->client()->actor->createReminder(new ActorReference('c-1', 'Cart'), new Reminder(
            'expire',
            new DateInterval('PT5S'),
            ['reason' => 'idle'],
            new DateInterval('PT1M'),
            repetitions: 3,
            failurePolicy: $policy,
        ));

        return $sidecar->rpcs[0]['request'];
    }
}
