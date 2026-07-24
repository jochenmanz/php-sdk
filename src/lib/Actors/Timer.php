<?php

declare(strict_types=1);


namespace Dapr\Actors;

use Dapr\Formats;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\Serializers\ISerialize;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;

/**
 * Class Timer
 *
 * Abstracts actor timers.
 *
 * @package Dapr\Actors
 */
class Timer implements ISerialize
{
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public DateInterval $period,
        public string $callback,
        public mixed $data = null,
    ) {}

    #[\Override]
    public function serialize(mixed $value, ISerializer $serializer): mixed
    {
        return $this->toArray();
    }

    #[ArrayShape(['dueTime' => 'string', 'period' => 'string', 'callback' => 'string', 'data' => 'array|null'])]
    public function toArray(): array
    {
        return [
            'dueTime' => Formats::normalizeInterval($this->dueTime),
            'period' => Formats::normalizeInterval($this->period),
            'callback' => $this->callback,
            'data' => $this->data,
        ];
    }
}
