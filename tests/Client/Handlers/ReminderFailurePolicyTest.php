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
final class ReminderFailurePolicyTest extends TestCase
{
    public function testThePolicyTravelsWithEverythingElse(): void
    {
        self::assertSame([
            'actor_type' => 'Cart',
            'actor_id' => 'c-1',
            'name' => 'expire',
            'due_time' => '0h0m5s0us',
            'period' => 'R3/P0Y0M0DT0H1M0S',
            'failure_policy' => ['constant' => ['interval' => ['seconds' => 1, 'nanos' => 500_000_000], 'max_retries' => 10]],
        ], self::register(JobFailurePolicy::constant('1.5s', 10)));
        self::assertSame(['drop' => []], self::register(JobFailurePolicy::drop())['failure_policy']);
    }

    #[TestWith(['1m'], 'interval in minutes')]
    #[TestWith(['-1s'], 'negative interval')]
    #[TestWith(['1sec'], 'unit that begins like seconds')]
    #[TestWith(['1s', -1], 'negative retries')]
    #[TestWith(['1s', 1, 'data'], 'data')]
    #[TestWith(['1s', 1, null, ''], 'no actor ID')]
    public function testWhatDaprWouldMisunderstandIsRejected(string $interval, ?int $retries = null, mixed $data = null, string $id = 'c-1'): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::register(JobFailurePolicy::constant($interval, $retries), $data, $id);
    }

    /**
     * @return array<string, mixed>
     */
    private static function register(JobFailurePolicy $policy, mixed $data = null, string $id = 'c-1'): array
    {
        $sidecar = new FakeSidecar()->respondToRpc('dapr.proto.runtime.v1.Dapr/RegisterActorReminder', []);
        $sidecar->client()->actor->createReminder(
            new ActorReference($id, 'Cart'),
            new Reminder('expire', new DateInterval('PT5S'), $data, new DateInterval('PT1M'), 3, $policy),
        );

        return $sidecar->rpcs[0]['request'];
    }
}
