<?php

declare(strict_types=1);

namespace Dapr\Testing;

/**
 * An event published to {@see FakeSidecar}.
 */
final readonly class PublishedEvent
{
    /**
     * @param mixed $data decoded JSON payload, or the raw body string for non-JSON content types
     * @param array<array-key, mixed> $metadata
     */
    public function __construct(
        public string $pubsubName,
        public string $topic,
        public mixed $data,
        public string $contentType = 'application/json',
        public array $metadata = [],
    ) {}

    /**
     * @param list<string> $segments decoded path segments following `/v1.0/publish/`
     *
     * @return list<self>
     *
     * @internal
     */
    public static function fromRequest(RecordedRequest $request, array $segments): array
    {
        if (count($segments) === 3 && $segments[0] === 'bulk') {
            /** @var list<array{event: mixed, contentType: string, metadata: array<string, string>}> $entries */
            $entries = $request->json();

            return array_map(
                static fn(array $entry): self => new self(
                    $segments[1],
                    $segments[2],
                    $entry['event'],
                    $entry['contentType'],
                    $entry['metadata'],
                ),
                $entries,
            );
        }

        $contentType = $request->headers['content-type'] ?? 'application/json';
        $names = array_map(
            static fn(int|string $name): string => preg_replace('/^metadata\./', '', (string) $name) ?? '',
            array_keys($request->query),
        );

        return [
            new self(
                $segments[0],
                $segments[1] ?? '',
                str_contains(strtolower($contentType), 'json') ? $request->json() : $request->body,
                $contentType,
                array_combine($names, $request->query),
            ),
        ];
    }
}
