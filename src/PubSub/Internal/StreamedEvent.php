<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\JsonValue;
use Dapr\Helpers\Internal\JsonHelper;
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

    /** Content types whose payload the sidecar puts into a stream. It leaves other payloads out. */
    private const string STREAMED = '#^(text/|application/(xml|json|cloudevents\+json|octet-stream)\s*(;|$))#i';

    /**
     * @param array<string, mixed> $message a decoded `TopicEventRequest`
     */
    public function __construct(
        private TopicRoute $route,
        private array $message,
    ) {}

    /**
     * @throws DaprException when the sidecar left the payload out
     */
    public function toRequest(): ServerRequestInterface
    {
        $type = (string) $this->message['data_content_type'];
        if ($this->message['data'] === '' && preg_match(self::STREAMED, $type) !== 1) {
            throw new DaprException(
                $type === ''
                    ? 'The event has no content type, so Dapr may have left out its payload'
                    : "Dapr does not stream payloads of the content type {$type}. Receive this topic over HTTP instead.",
            );
        }
        $attributes = $this->attributes();
        $event = self::withData($attributes, (string) $this->message['data'], $attributes['datacontenttype']);
        $body = $this->route->isBulk ? $this->inBulkEnvelope($event) : $event;
        // A publisher may put anything into these attributes, but not everything is allowed in a header.
        $trace = array_filter(
            array_intersect_key($attributes, self::TRACE_HEADERS),
            static fn(mixed $value): bool => is_string($value) && preg_match('/^[\x21-\x7E\t ]+$/D', $value) === 1,
        );

        return AppRequest::create(
            'POST',
            $this->route->route,
            [
                'Content-Type' => 'application/cloudevents+json',
                ...array_map(strval(...), $trace),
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
            'id' => $this->message['id'],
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
        $isJson = preg_match('#^application/(?:[^;]+\+)?json\s*(;|$)#i', $contentType) === 1;
        $data = $isJson && $data === '' ? 'null' : $data; // the sidecar sends nothing for a JSON null
        $isJson = $isJson && json_validate($data);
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
                'entryId' => $this->message['id'],
                'contentType' => $isRaw ? $this->message['data_content_type'] : 'application/cloudevents+json',
            ]),
            0,
            -1,
        );

        return "{\"entries\":[{$entry},\"event\":{$content}}]}";
    }
}
