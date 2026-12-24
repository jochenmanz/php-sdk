<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\MetadataQuery;

final class SecretsHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads one secret.
     *
     * @param array<string, string|int|float|bool> $metadata
     *
     * @return array<string, string>|null the secret's values by name (most stores have one, under the key itself), or `null` when the sidecar answers without a secret
     *
     * @throws DaprException when the sidecar cannot read the secret
     */
    public function get(string $storeName, string $key, array $metadata = []): ?array
    {
        /** @var array<string, string>|null checked right here */
        return $this->read($storeName, $key, $metadata, self::isSecret(...));
    }

    /**
     * Reads every secret the app may access.
     *
     * @param array<string, string|int|float|bool> $metadata
     *
     * @return array<string, array<string, string>> the values of each secret (as in {@see get()}) by key
     *
     * @throws DaprException when the sidecar cannot read the secrets
     */
    public function getBulk(string $storeName, array $metadata = []): array
    {
        $isValid = static fn(array $all): bool => array_all(
            $all,
            static fn(mixed $values): bool => $values === null || is_array($values) && self::isSecret($values),
        );
        /** @var array<string, array<string, string>|null> $all checked right here */
        $all = $this->read($storeName, 'bulk', $metadata, $isValid) ?? [];

        // Go encodes an empty map that was never filled as `null`.
        return array_map(
            /**
             * @param array<string, string>|null $values
             *
             * @return array<string, string>
             */
            static fn(?array $values): array => $values ?? [],
            $all,
        );
    }

    /**
     * @param array<string, string|int|float|bool> $metadata
     * @param \Closure(array<array-key, mixed>): bool $isValid
     *
     * @return array<array-key, mixed>|null
     *
     * @throws MalformedResponse
     */
    private function read(string $storeName, string $key, array $metadata, \Closure $isValid): ?array
    {
        $storeName = PathSegment::encode($storeName, 'storeName');
        $key = PathSegment::encode($key, 'key');
        $response = Await::response($this->transport, 'GET', "/v1.0/secrets/{$storeName}/{$key}", [
            'query' => MetadataQuery::from($metadata),
        ]);
        $body = $response->getBody()->getContents();
        $trimmed = trim($body);
        if ($trimmed === '' || $trimmed === 'null') {
            return null;
        }

        $expected = 'a JSON object with strings, or null';
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked right below
        $decoded = ResponseJson::parse($response, $trimmed, $expected);

        return is_array($decoded) && $isValid($decoded)
            ? $decoded
            : throw MalformedResponse::expected($expected, $response, $body);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function isSecret(array $values): bool
    {
        return array_all($values, static fn(mixed $value): bool => is_string($value));
    }
}
