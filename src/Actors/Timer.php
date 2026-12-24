<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Helpers\Internal\IntervalHelper;
use DateInterval;

final readonly class Timer implements \JsonSerializable
{
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public DateInterval $period,
        public string $callback,
        public mixed $data = null,
    ) {}

    /**
     * @internal
     *
     * @param array{name?: string, dueTime?: string, period?: string, callback?: string, data?: mixed, ...} $data the
     *                                                               fields as Dapr returns them; a timer without a period
     *                                                               fires once
     *
     * @throws \InvalidArgumentException when `dueTime` or `period` is not in a supported Dapr format
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? '',
            dueTime: IntervalHelper::untilDue($data['dueTime'] ?? ''),
            period: IntervalHelper::fromDaprInterval($data['period'] ?? '') ?? new DateInterval('PT0S'),
            callback: $data['callback'] ?? '',
            data: $data['data'] ?? null,
        );
    }

    /**
     * @return array{dueTime: string, period: string, callback: string, data: mixed}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'dueTime' => IntervalHelper::normalizeInterval($this->dueTime),
            'period' => IntervalHelper::normalizeInterval($this->period),
            'callback' => $this->callback,
            'data' => $this->data,
        ];
    }
}
