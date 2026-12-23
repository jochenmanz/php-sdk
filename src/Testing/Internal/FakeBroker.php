<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Testing\PublishedEvent;
use Dapr\Testing\RecordedRequest;

/**
 * The pub/sub brokers of {@see \Dapr\Testing\FakeSidecar}, which keep every published event and deliver none.
 *
 * @internal
 */
final class FakeBroker
{
    /** @var list<PublishedEvent> */
    public private(set) array $events = [];

    /**
     * @param list<string> $segments decoded path segments following `/v1.0/publish/`
     */
    public function publish(RecordedRequest $request, array $segments): void
    {
        $isBulk = count($segments) === 3 && $segments[0] === 'bulk';
        $this->events = [
            ...$this->events,
            ...($isBulk ? self::bulk($request, $segments[1], $segments[2]) : [self::single($request, $segments)]),
        ];
    }

    /**
     * @return list<PublishedEvent>
     */
    private static function bulk(RecordedRequest $request, string $pubsubName, string $topic): array
    {
        /** @var list<array{event: mixed, contentType: string, metadata: array<string, string>}> $entries */
        $entries = $request->json();

        return array_map(
            static fn(array $entry): PublishedEvent => new PublishedEvent(
                $pubsubName,
                $topic,
                $entry['event'],
                $entry['contentType'],
                $entry['metadata'],
            ),
            $entries,
        );
    }

    /**
     * @param list<string> $segments
     */
    private static function single(RecordedRequest $request, array $segments): PublishedEvent
    {
        $contentType = $request->headers['content-type'] ?? 'application/json';
        $names = array_map(
            static fn(int|string $name): string => preg_replace('/^metadata\./', '', (string) $name) ?? '',
            array_keys($request->query),
        );

        return new PublishedEvent(
            $segments[0],
            $segments[1] ?? '',
            str_contains(strtolower($contentType), 'json') ? $request->json() : $request->body,
            $contentType,
            array_combine($names, $request->query),
        );
    }
}
