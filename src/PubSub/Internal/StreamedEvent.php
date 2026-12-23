<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Dapr\Grpc\Internal\JsonValue;
use Dapr\Helpers\JsonHelper;
use Dapr\Worker\Internal\AppRequest;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One event of a topic stream, translated into the HTTP delivery that the app's callback handler expects.
 *
 * @internal
 */
final readonly class StreamedEvent
{
    private const array TRACE_HEADERS = ['traceparent' => true, 'tracestate' => true];

    public string $id;

    /**
     * @param array<string, mixed> $message a decoded `TopicEventRequest`
     */
    public function __construct(
        private TopicRoute $route,
        private array $message,
    ) {
        /** @var string $id */
        $id = $message['id'];
        $this->id = $id;
    }

    public function toRequest(): ServerRequestInterface
    {
        $attributes = $this->attributes();
        $event = self::withData($attributes, (string) $this->message['data'], $attributes['datacontenttype']);
        $body = $this->route->isBulk ? $this->inBulkEnvelope($event) : $event;
        $trace = array_intersect_key($attributes, self::TRACE_HEADERS);

        return AppRequest::create(
            'POST',
            $this->route->route,
            [
                'Content-Type' => 'application/cloudevents+json',
                ...array_map(strval(...), array_filter($trace, is_string(...))),
            ],
            $body,
        );
    }

    /**
     * @return array{specversion: string, id: string, source: string, type: string, datacontenttype: string, ...}
     */
    private function attributes(): array
    {
        /** @var array{fields: array<string, array<string, mixed>>} $extensions */
        $extensions = $this->message['extensions'] ?? ['fields' => []];
        $attributes = array_filter(
            array_map(JsonValue::fromMessage(...), $extensions['fields']),
            static fn(mixed $value): bool => $value !== '',
        );

        /** @var array{specversion: string, id: string, source: string, type: string, datacontenttype: string, ...} */
        return [
            ...$attributes,
            'specversion' => $this->message['spec_version'],
            'id' => $this->id,
            'source' => $this->message['source'],
            'type' => $this->message['type'],
            'datacontenttype' => $this->message['data_content_type'],
            'topic' => $this->message['topic'],
            'pubsubname' => $this->message['pubsub_name'],
        ];
    }

    /**
     * Adds the payload to the JSON of the event. JSON is copied verbatim, so numbers and empty objects stay as published.
     *
     * @param array<array-key, mixed> $attributes
     */
    private static function withData(array $attributes, string $data, string $contentType): string
    {
        $isJson = preg_match('#^application/(?:[^;]+\+)?json\b#i', $contentType) === 1 && json_validate($data);
        [$name, $value] = match (true) {
            $isJson => ['data', $data],
            mb_check_encoding($data, 'UTF-8') && !str_starts_with($contentType, 'application/octet-stream') => [
                'data',
                JsonHelper::encode($data),
            ],
            default => ['data_base64', JsonHelper::encode(base64_encode($data))],
        };

        return substr(JsonHelper::encode($attributes), 0, -1) . ",\"{$name}\":{$value}}";
    }

    /**
     * A route with bulk delivery expects a list of events; a stream always delivers one at a time.
     */
    private function inBulkEnvelope(string $event): string
    {
        $isRaw = in_array($this->route->metadata['rawPayload'] ?? '', ['1', 't', 'T', 'true', 'True', 'TRUE'], true);
        $content = $isRaw ? JsonHelper::encode(base64_encode((string) $this->message['data'])) : $event;
        $entry = substr(
            JsonHelper::encode([
                'entryId' => $this->id,
                'contentType' => $isRaw ? $this->message['data_content_type'] : 'application/cloudevents+json',
            ]),
            0,
            -1,
        );

        return "{\"entries\":[{$entry},\"event\":{$content}}]}";
    }
}
