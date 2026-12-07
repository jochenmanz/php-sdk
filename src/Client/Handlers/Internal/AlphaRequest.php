<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal Request shapes shared by the alpha vector and search handlers. */
final class AlphaRequest
{
    /**
     * Builds `/v1.0-alpha1/{family}/{segments}`. Every segment is percent-encoded, so pass literal
     * words (`collections`, `vectors`) and dynamic values as separate segments.
     *
     * @throws \InvalidArgumentException for an empty, `.` or `..` segment, which would climb out of the path
     */
    public static function path(string $family, string ...$segments): string
    {
        return '/v1.0-alpha1/' . $family . '/' . implode('/', array_map(PathSegment::encode(...), $segments));
    }

    /**
     * Sends the fields as a JSON object body.
     *
     * @param array<string, mixed> $fields
     * @return PromiseInterface<ResponseInterface>
     */
    public static function json(
        SidecarTransport $transport,
        string $method,
        string $path,
        array $fields,
    ): PromiseInterface {
        return $transport->request($method, $path, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => JsonHelper::encode((object) $fields),
        ]);
    }

    /**
     * @param array<string, string> $metadata
     * @return array{query: array<string, mixed>}
     */
    public static function query(array $metadata): array
    {
        return ['query' => MetadataQuery::from($metadata)];
    }

    /** @return array<string, mixed> `[$key => $value]`, or nothing when the value is null. */
    public static function optional(string $key, mixed $value): array
    {
        return $value === null ? [] : [$key => $value];
    }

    /**
     * @param array<array-key, mixed>|null $value
     * @return array<string, object> `[$key => (object) $value]`, or nothing when the value is null.
     */
    public static function optionalObject(string $key, ?array $value): array
    {
        return $value === null ? [] : [$key => (object) $value];
    }
}
