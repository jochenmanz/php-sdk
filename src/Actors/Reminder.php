<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Client\JobFailurePolicy;
use Dapr\Helpers\Internal\IntervalHelper;
use DateInterval;

final readonly class Reminder implements \JsonSerializable
{
    /**
     * @param ?JobFailurePolicy $failurePolicy what Dapr does when {@see Actor::remind()} fails. Without one, it repeats the call
     *        three times and then gives up until the next period. Dapr does not report the policy of a stored reminder, and allows no `$data`
     *        together with one.
     */
    // @mago-expect lint:excessive-parameter-list — the fields of the Dapr reminder
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public mixed $data = null,
        public ?DateInterval $period = null,
        public int $repetitions = -1,
        public ?JobFailurePolicy $failurePolicy = null,
    ) {}

    /**
     * @internal
     *
     * @throws \InvalidArgumentException when `dueTime` or `period` is not in a supported Dapr format
     *
     * @param array{dueTime?: string, data?: string|int|float|bool|array<array-key, mixed>|null, period?: string, repetitions?: int|null}|null $api
     */
    public static function fromApi(string $name, ?array $api): ?Reminder
    {
        if ($api === null) {
            return null;
        }

        return self::fromArray([
            'name' => $name,
            'dueTime' => $api['dueTime'] ?? '',
            'data' => $api['data'] ?? '[]',
            'period' => $api['period'] ?? '',
            'repetitions' => $api['repetitions'] ?? null,
        ]);
    }

    /**
     * @internal
     *
     * @throws \InvalidArgumentException when `dueTime` or `period` is not in a supported Dapr format
     *
     * @param array{name?: string, dueTime?: string, data?: string|int|float|bool|array<array-key, mixed>|null, period?: string, repetitions?: int|null} $data
     */
    public static function fromArray(array $data): self
    {
        $period = $data['period'] ?? '';

        return new self(
            name: $data['name'] ?? '',
            dueTime: IntervalHelper::untilDue($data['dueTime'] ?? ''),
            data: is_string($data['data'] ?? null) ? json_decode($data['data'], true) ?? [] : $data['data'] ?? [],
            period: IntervalHelper::fromDaprInterval($period),
            // Repeating ISO-8601 periods (`R3/PT5S`) supply the repetition count when omitted separately.
            repetitions: $data['repetitions'] ?? IntervalHelper::repetitionsOf($period) ?? -1,
        );
    }

    /**
     * @return array{dueTime: string, period: string, data: mixed}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'dueTime' => IntervalHelper::normalizeInterval($this->dueTime),
            'period' => IntervalHelper::reminderPeriod($this->period, $this->repetitions),
            'data' => $this->data,
        ];
    }
}
