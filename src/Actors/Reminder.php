<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Helpers\IntervalHelper;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;

class Reminder implements \JsonSerializable
{
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public mixed $data = null,
        public ?DateInterval $period = null,
        public int $repetitions = -1,
    ) {}

    /**
     * @param array{dueTime?: string, data?: string|int|float|bool|array<array-key, mixed>|null, period?: string, repetitions?: int}|null $api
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
            'repetitions' => $api['repetitions'] ?? -1,
        ]);
    }

    /**
     * @param array{name?: string, dueTime?: string, data?: string|int|float|bool|array<array-key, mixed>|null, period?: string, repetitions?: int} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? '',
            // Dapr sends an empty dueTime when invoking an already-due reminder
            dueTime: IntervalHelper::fromDaprInterval($data['dueTime'] ?? '') ?? new DateInterval('PT0S'),
            data: is_string($data['data'] ?? null) ? json_decode($data['data'], true) ?? [] : $data['data'] ?? [],
            period: IntervalHelper::fromDaprInterval($data['period'] ?? ''),
            repetitions: $data['repetitions'] ?? -1,
        );
    }

    #[ArrayShape(['dueTime' => 'string', 'period' => 'string', 'data' => 'mixed'])]
    public function jsonSerialize(): array
    {
        if ($this->repetitions >= 0) {
            return [
                'dueTime' => IntervalHelper::normalizeInterval($this->dueTime),
                'period' => "R{$this->repetitions}/" . IntervalHelper::normalizeInterval($this->period),
                'data' => $this->data,
            ];
        }

        return [
            'dueTime' => IntervalHelper::normalizeInterval($this->dueTime),
            'period' => IntervalHelper::normalizeInterval($this->period),
            'data' => $this->data,
        ];
    }
}
