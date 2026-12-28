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
final readonly class CloudEvent implements \JsonSerializable
{
    private const string SPEC_VERSION = '1.0';

    /** What {@see self::$extensions} does not hold. */
    private const array ATTRIBUTES = [
        'specversion' => true,
        'id' => true,
        'source' => true,
        'type' => true,
        'data' => true,
        'data_base64' => true,
        'datacontenttype' => true,
        'dataschema' => true,
        'subject' => true,
        'time' => true,
        'traceid' => true,
        'topic' => true,
        'pubsubname' => true,
    ];

    /**
     * @param string $id identifies the event together with `$source`
     * @param string|null $traceId sent and received as the `traceid` attribute
     * @param string|null $topic set by the sidecar on delivery and never sent
     * @param string|null $pubsubName set by the sidecar on delivery and never sent
     * @param string|null $dataSchema URI of the schema of `$data`
     * @param array<string, mixed> $extensions attributes of your own by name, such as `['tenantid' => 'acme']`. The specification allows
     *                                         only lowercase letters and digits in a name, and text, integers and booleans as values.
     *                                         A delivered event also has those of Dapr here, such as `traceparent`.
     *
     * @throws InvalidArgumentException when `$id`, `$source` or `$type` is empty, or an extension has the name of another attribute
     */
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
        public ?string $dataSchema = null,
        public array $extensions = [],
    ) {
        foreach (['id' => $id, 'source' => $source, 'type' => $type] as $name => $value) {
            if ($value === '') {
                throw new InvalidArgumentException("Cloud Event has an empty '{$name}' attribute");
            }
        }
        foreach (array_intersect_key($extensions, self::ATTRIBUTES) as $name => $_) {
            throw new InvalidArgumentException(
                "'{$name}' is an attribute of every Cloud Event and cannot be an extension",
            );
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
     * Attributes that the specification does not know go into {@see self::$extensions}. `data_base64` (Dapr's raw-payload wrapper) is decoded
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

        /** @var array<string, mixed> $extensions */
        $extensions = array_diff_key($raw, self::ATTRIBUTES);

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
            dataSchema: self::optionalAttribute($raw, 'dataschema'),
            extensions: $extensions,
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

        // Some publishers send an attribute without a value as empty text, which the specification does not allow.
        $text = is_scalar($value) ? (string) $value : '';

        return $text === '' ? null : $text;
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
     * @throws LogicException when the content type, the schema or the subject is an empty string
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        if ($this->dataContentType === '' || $this->dataSchema === '' || $this->subject === '') {
            throw new LogicException('Cloud Event has an empty content type, schema or subject');
        }

        $isBinary = is_string($this->data) && !mb_check_encoding($this->data, 'UTF-8');

        return array_filter(
            [
                'id' => $this->id,
                'source' => $this->source,
                'specversion' => self::SPEC_VERSION,
                'type' => $this->type,
                'datacontenttype' => $this->dataContentType,
                'dataschema' => $this->dataSchema,
                'subject' => $this->subject,
                'time' => $this->time === null ? null : self::formatTime($this->time),
                $isBinary ? 'data_base64' : 'data' => $isBinary ? base64_encode($this->data) : $this->data,
                'traceid' => $this->traceId,
            ] + $this->extensions,
            static fn(mixed $value): bool => $value !== null,
        );
    }
}
