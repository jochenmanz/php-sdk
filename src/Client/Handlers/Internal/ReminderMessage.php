<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\JobFailurePolicy;
use Dapr\Helpers\Internal\JsonHelper;

/**
 * Writes the `RegisterActorReminderRequest` message of the sidecar.
 *
 * @internal
 */
final class ReminderMessage
{
    private function __construct() {}

    /**
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when the interval of the policy is not a duration such as `1.5s`
     */
    public static function of(ActorReference $actor, Reminder $reminder, JobFailurePolicy $policy): array
    {
        $fields = $reminder->jsonSerialize();

        return [
            'actor_type' => $actor->getActorType(),
            'actor_id' => $actor->getActorId(),
            'name' => $reminder->name,
            'due_time' => $fields['dueTime'],
            'period' => $fields['period'],
            'data' => JsonHelper::encode($fields['data']),
            'failure_policy' => $policy->retries
                ? ['constant' => [
                    'interval' => self::duration($policy->interval),
                    'max_retries' => $policy->maxRetries,
                ]]
                : ['drop' => []],
        ];
    }

    /**
     * @return array{seconds: int, nanos: int}|null
     */
    private static function duration(?string $interval): ?array
    {
        if ($interval === null) {
            return null;
        }
        if (preg_match('/^(\d{1,12})(?:\.(\d{1,9}))?s$/D', $interval, $parts) !== 1) {
            throw new \InvalidArgumentException(
                "The interval of a failure policy must be a duration such as 1.5s, not '{$interval}'.",
            );
        }

        return ['seconds' => (int) $parts[1], 'nanos' => (int) str_pad($parts[2] ?? '', 9, '0')];
    }
}
