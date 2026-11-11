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
    public ?string $data_content_type = null;
    public ?string $subject = null;
    public ?DateTimeImmutable $time = null;
    public string $spec_version = '1.0';
    public mixed $data;
    public ?string $trace_id = null;
    public ?string $topic = null;
    public ?string $pubsub_name = null;

    public function __construct() {}

    public static function parse(string $json): CloudEvent
    {
        // @mago-expect analysis:mixed-assignment — json_decode() returns mixed; the array guard narrows decoded objects below.
        $raw = json_decode($json, true);

        if (!is_array($raw)) {
            throw new InvalidArgumentException('CloudEvent JSON must decode to an array');
        }

        return self::fromArray($raw);
    }

    /**
     * Decodes the CloudEvent JSON object Dapr delivers or an app publishes.
     *
     * Extension attributes such as `traceparent` are ignored. `data_base64` (Dapr's raw-payload wrapping) is decoded
     * into `data`. An unparseable `time` leaves {@see self::$time} null instead of failing.
     *
     * @param array<array-key, mixed> $raw
     *
     * @throws InvalidArgumentException when the spec version is not 1.0, `id`, `source` or `type` is missing, or
     *                                  `data_base64` is not valid base64
     */
    public static function fromArray(array $raw): CloudEvent
    {
        if (($raw['specversion'] ?? '') !== '1.0') {
            throw new InvalidArgumentException('Cloud Event must be spec version 1.0');
        }

        $event = new CloudEvent();
        $event->id = self::requiredAttribute($raw, 'id');
        $event->source = self::requiredAttribute($raw, 'source');
        $event->type = self::requiredAttribute($raw, 'type');
        $event->data_content_type = self::optionalAttribute($raw, 'datacontenttype');
        $event->subject = self::optionalAttribute($raw, 'subject');
        $event->pubsub_name = self::optionalAttribute($raw, 'pubsubname');
        $event->topic = self::optionalAttribute($raw, 'topic');
        $event->trace_id = self::optionalAttribute($raw, 'traceid');
        $event->time = self::parseTime($raw['time'] ?? null);

        if (array_key_exists('data_base64', $raw)) {
            // @mago-expect analysis:mixed-assignment — event JSON has no static type; it is checked below
            $encoded = $raw['data_base64'];
            $decoded = is_string($encoded) ? base64_decode($encoded, strict: true) : false;
            $event->data = $decoded === false
                ? throw new InvalidArgumentException('Cloud Event data_base64 is not valid base64')
                : $decoded;

            return $event;
        }

        $event->data = $raw['data'] ?? null;

        return $event;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function requiredAttribute(array $raw, string $name): string
    {
        if (self::optionalAttribute($raw, $name) === '') {
            throw new InvalidArgumentException("Cloud Event has an empty '{$name}' attribute");
        }
        return (
            self::optionalAttribute($raw, $name) ?? throw new InvalidArgumentException(
                "Cloud Event has no '{$name}' attribute",
            )
        );
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function optionalAttribute(array $raw, string $name): ?string
    {
        // @mago-expect analysis:mixed-assignment — event JSON has no static type; it is checked below
        $value = $raw[$name] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Parses an RFC 3339 timestamp: `Z` or a numeric offset, with or without fractional seconds. Go writes up to
     * nanoseconds; the part beyond microseconds is dropped, which `DateTimeImmutable` cannot hold.
     */
    private static function parseTime(mixed $time): ?DateTimeImmutable
    {
        if (!is_string($time)) {
            return null;
        }

        $time = preg_replace('/(\.\d{6})\d+/', '$1', $time) ?? $time;
        foreach (['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $time);
            if ($parsed !== false && DateTimeImmutable::getLastErrors() === false) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * Writes an RFC 3339 timestamp that {@see self::parseTime()} reads back as the same instant: `Z` for UTC, the
     * numeric offset otherwise, and fractional seconds (microseconds) only when there are any.
     */
    private static function formatTime(DateTimeImmutable $time): string
    {
        $timestamp = $time->format($time->format('u') === '000000' ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i:s.u');

        return $timestamp . ($time->getOffset() === 0 ? 'Z' : $time->format('P'));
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
            $json['time'] = self::formatTime($this->time);
        }
        // @mago-expect lint:no-isset — data may be uninitialized; isset also preserves null omission in serialization.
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

        if ($this->data_content_type !== null && $this->data_content_type === '') {
            return false;
        }

        if ($this->subject !== null && $this->subject === '') {
            return false;
        }

        return true;
    }
}
