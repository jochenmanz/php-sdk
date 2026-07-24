<?php

declare(strict_types=1);


namespace Dapr\Actors;

use Dapr\Deserialization\Deserializers\IDeserialize;
use Dapr\Deserialization\IDeserializer;
use Dapr\Formats;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\Serializers\ISerialize;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;

/**
 * Class Reminder
 *
 * Abstracts actor reminders
 *
 * @package Dapr\Actors
 */
class Reminder implements ISerialize, IDeserialize
{
    /**
     * Reminder constructor.
     *
     * @param string $name The name of the reminder
     * @param DateInterval $dueTime The due time of the reminder
     * @param mixed $data The data to pass to the reminder
     * @param DateInterval|null $period The period of the reminder
     */
    public function __construct(
        public string $name,
        public DateInterval $dueTime,
        public mixed $data,
        public null|DateInterval $period = null,
        public int $repetitions = -1,
    ) {}

    /**
     * @param string $name The name of the reminder
     * @param array|null $api
     *
     * @return Reminder|null
     */
    public static function fromApi(string $name, null|array $api): null|Reminder
    {
        if ($api === null) {
            return null;
        }

        return new Reminder(
            $name,
            Formats::fromDaprInterval($api['dueTime']),
            json_decode($api['data'], true) ?? [],
            Formats::fromDaprInterval($api['period'] ?? ''),
        );
    }

    #[\Override]
    public static function deserialize(mixed $value, IDeserializer $deserializer): mixed
    {
        return new Reminder(
            '',
            Formats::fromDaprInterval($value['dueTime']),
            json_decode($value['data'] ?? []),
            Formats::fromDaprInterval($value['period'] ?? ''),
        );
    }

    #[ArrayShape(['dueTime' => 'string', 'period' => 'string', 'data' => 'false|string'])]
    public function toArray(): array
    {
        return [
            'dueTime' => Formats::normalizeInterval($this->dueTime),
            'period' => Formats::normalizeInterval($this->period),
            'data' => json_encode($this->data),
        ];
    }

    #[\Override]
    public function serialize(mixed $value, ISerializer $serializer): mixed
    {
        if ($this->repetitions >= 0) {
            return [
                'dueTime' => Formats::normalizeInterval($this->dueTime),
                'period' => "R{$this->repetitions}/" . $serializer->asArray($this->period),
                'data' => $serializer->asJson($this->data),
            ];
        }

        return [
            'dueTime' => Formats::normalizeInterval($this->dueTime),
            'period' => Formats::normalizeInterval($this->period),
            'data' => $serializer->asJson($this->data),
        ];
    }
}
