<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * A CloudEvent 1.0. Pass one to {@see \Dapr\Client\Handlers\PubSubHandler::publish()} to choose its attributes; otherwise the sidecar wraps the
 * payload in an event of its own.
 */
// @mago-expect lint:cyclomatic-complexity — one check per attribute of untyped JSON
final readonly class CloudEvent implements \JsonSerializable
{
    private const string SPEC_VERSION = '1.0';

    /**
     * @param string $id identifies the event together with `$source`
     * @param string|null $traceId sent and received as the `traceid` attribute
     * @param string|null $topic set by the sidecar on delivery and never sent
     * @param string|null $pubsubName set by the sidecar on delivery and never sent
     *
     * @throws InvalidArgumentException when `$id`, `$source` or `$type` is empty
     */
    // @mago-expect lint:excessive-parameter-list — the attributes of the CloudEvents specification
    public function __construct(
        public string $id,
        public string $source,
        public string $type,
        public mixed $data = null,
        public ?string $dataContentType = null,
        public ?string $subject = null,
        public ?DateTimeImmutable $time = null,
        public ?string $traceId = null,
        public ?string $topic = null,
        public ?string $pubsubName = null,
    ) {
        foreach (['id' => $id, 'source' => $source, 'type' => $type] as $name => $value) {
            if ($value === '') {
                throw new InvalidArgumentException("Cloud Event has an empty '{$name}' attribute");
            }
        }
    }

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
     * @internal
     *
     * Decodes a CloudEvent JSON object delivered by Dapr or published by an app.
     *
     * Extension attributes such as `traceparent` are ignored. `data_base64` (Dapr's raw-payload wrapper) is decoded
     * into `data`. An unparseable `time` leaves {@see self::$time} null rather than throwing.
     *
     * @param array<array-key, mixed> $raw
     *
     * @throws InvalidArgumentException when the spec version is not 1.0, `id`, `source`, or `type` is missing, or
     *                                  `data_base64` is invalid base64
     */
    public static function fromArray(array $raw): CloudEvent
    {
        if (($raw['specversion'] ?? '') !== self::SPEC_VERSION) {
            throw new InvalidArgumentException('Cloud Event must be spec version 1.0');
        }

        return new CloudEvent(
            id: self::requiredAttribute($raw, 'id'),
            source: self::requiredAttribute($raw, 'source'),
            type: self::requiredAttribute($raw, 'type'),
            data: self::data($raw),
            dataContentType: self::optionalAttribute($raw, 'datacontenttype'),
            subject: self::optionalAttribute($raw, 'subject'),
            time: self::parseTime($raw['time'] ?? null),
            traceId: self::optionalAttribute($raw, 'traceid'),
            topic: self::optionalAttribute($raw, 'topic'),
            pubsubName: self::optionalAttribute($raw, 'pubsubname'),
        );
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function data(array $raw): mixed
    {
        if (!array_key_exists('data_base64', $raw)) {
            return $raw['data'] ?? null;
        }
        // @mago-expect analysis:mixed-assignment — event JSON has no static type; it is checked below
        $encoded = $raw['data_base64'];
        $decoded = is_string($encoded) ? base64_decode($encoded, strict: true) : false;

        return $decoded === false
            ? throw new InvalidArgumentException('Cloud Event data_base64 is not valid base64')
            : $decoded;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function requiredAttribute(array $raw, string $name): string
    {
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
     * Parses an RFC 3339 timestamp (`Z` or numeric offset, with or without fractional seconds).
     * Go formats timestamps with up to nanosecond precision; digits past microseconds are truncated because
     * `DateTimeImmutable` cannot represent them.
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
     * Formats an RFC 3339 timestamp that round-trips through {@see self::parseTime()}: `Z` for UTC, numeric offset
     * otherwise, and microsecond precision only when non-zero.
     */
    private static function formatTime(DateTimeImmutable $time): string
    {
        $timestamp = $time->format($time->format('u') === '000000' ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i:s.u');

        return $timestamp . ($time->getOffset() === 0 ? 'Z' : $time->format('P'));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LogicException when the content type or the subject is an empty string
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        if ($this->dataContentType === '' || $this->subject === '') {
            throw new LogicException('Cloud Event has an empty content type or subject');
        }

        return array_filter(
            [
                'id' => $this->id,
                'source' => $this->source,
                'specversion' => self::SPEC_VERSION,
                'type' => $this->type,
                'datacontenttype' => $this->dataContentType,
                'subject' => $this->subject,
                'time' => $this->time === null ? null : self::formatTime($this->time),
                'data' => $this->data,
                'traceid' => $this->traceId,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }
}
