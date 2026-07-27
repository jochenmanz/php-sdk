<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

// @mago-expect lint:cyclomatic-complexity — CloudEvent spec has many fields
// @mago-expect lint:too-many-properties — CloudEvent spec has many fields
class CloudEvent implements \JsonSerializable
{
    public string $id;
    public string $source;
    public string $type;
    public null|string $data_content_type = null;
    public null|string $subject = null;
    public null|DateTimeImmutable $time = null;
    public string $spec_version = '1.0';
    public mixed $data;
    public null|string $trace_id = null;
    public null|string $topic = null;
    public null|string $pubsub_name = null;

    public function __construct() {}

    public static function parse(string $json): CloudEvent
    {
        $raw = json_decode($json, true);

        if (!is_array($raw)) {
            throw new InvalidArgumentException('CloudEvent JSON must decode to an array');
        }

        return self::fromArray($raw);
    }

    public static function fromArray(array $raw): CloudEvent
    {
        if (($raw['specversion'] ?? '') !== '1.0') {
            throw new InvalidArgumentException('Cloud Event must be spec version 1.0');
        }

        $event = new CloudEvent();
        $event->spec_version = $raw['specversion'];
        $event->id = (string) $raw['id'];
        $event->source = (string) $raw['source'];
        $event->type = (string) $raw['type'];
        $event->data_content_type = $raw['datacontenttype'] ?? null;
        $event->subject = $raw['subject'] ?? null;
        $event->pubsub_name = $raw['pubsubname'] ?? null;
        $event->topic = $raw['topic'] ?? null;
        $event->trace_id = $raw['traceid'] ?? null;

        $time = $raw['time'] ?? null;
        if ($time !== null && $time !== '') {
            $event->time = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $time)
                ?? new DateTimeImmutable($time);
        }

        if (isset($raw['data_base64'])) {
            $event->data = base64_decode($raw['data_base64'], strict: true);
            return $event;
        }

        $event->data = $raw['data'] ?? null;

        return $event;
    }

    public function jsonSerialize(): array
    {
        if (!$this->validate()) {
            throw new LogicException('Cloud event is not valid!');
        }

        $json = [
            'id' => $this->id,
            'source' => $this->source,
            'specversion' => $this->spec_version,
            'type' => $this->type,
        ];

        if ($this->data_content_type !== null) {
            $json['datacontenttype'] = $this->data_content_type;
        }
        if ($this->subject !== null) {
            $json['subject'] = $this->subject;
        }
        if ($this->time !== null) {
            $json['time'] = $this->time->format(\DateTimeInterface::ATOM) . 'Z';
        }
        if (isset($this->data)) {
            $json['data'] = $this->data;
        }
        if ($this->trace_id !== null) {
            $json['traceid'] = $this->trace_id;
        }

        return $json;
    }

    public function validate(): bool
    {
        if ($this->spec_version !== '1.0') {
            return false;
        }

        if ($this->id === '' || $this->source === '' || $this->type === '') {
            return false;
        }

        if (isset($this->data_content_type) && ($this->data_content_type === null || $this->data_content_type === '')) {
            return false;
        }

        if (isset($this->subject) && ($this->subject === null || $this->subject === '')) {
            return false;
        }

        return true;
    }
}
