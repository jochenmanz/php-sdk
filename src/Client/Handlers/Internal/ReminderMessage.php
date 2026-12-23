<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\JobFailurePolicy;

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
     * @throws \InvalidArgumentException when the reminder has data, or the policy an interval that is not a duration such as
     *                                   `1.5s` or a negative number of retries
     */
    public static function of(ActorReference $actor, Reminder $reminder, JobFailurePolicy $policy): array
    {
        if ($reminder->data !== null) {
            // Dapr would hand it back as a base64 string
            throw new \InvalidArgumentException(
                'Dapr does not support data in a reminder with a failure policy. Keep it in the state of the actor.',
            );
        }
        if (($policy->maxRetries ?? 0) < 0) {
            throw new \InvalidArgumentException('The number of retries must not be negative.');
        }
        $fields = $reminder->jsonSerialize();

        return [
            'actor_type' => $actor->getActorType(),
            'actor_id' => $actor->getActorId(),
            'name' => $reminder->name,
            'due_time' => $fields['dueTime'],
            'period' => $fields['period'],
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
