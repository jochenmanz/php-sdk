<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal Request shapes shared by the alpha vector and search handlers. */
final class AlphaRequest
{
    /**
     * Builds `/v1.0-alpha1/{family}/{segments}`. Each segment is percent-encoded individually, so pass literal words
     * (`collections`, `vectors`) and dynamic values as separate arguments.
     *
     * @throws \InvalidArgumentException for an empty, `.`, or `..` segment (prevents path traversal)
     */
    public static function path(string $family, string ...$segments): string
    {
        return '/v1.0-alpha1/' . $family . '/' . implode('/', array_map(PathSegment::encode(...), $segments));
    }

    /**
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
}
