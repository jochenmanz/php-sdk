<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Helpers\FormatsHelper;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;

class Timer implements \JsonSerializable
{
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public DateInterval $period,
        public string $callback,
        public mixed $data = null,
    ) {}

    #[ArrayShape(['dueTime' => 'string', 'period' => 'string', 'callback' => 'string', 'data' => 'mixed'])]
    public function jsonSerialize(): array
    {
        return [
            'dueTime' => FormatsHelper::normalizeInterval($this->dueTime),
            'period' => FormatsHelper::normalizeInterval($this->period),
            'callback' => $this->callback,
            'data' => $this->data,
        ];
    }
}
