<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class SidecarConfig
{
    public function __construct(
        public string $httpEndpoint = 'http://localhost:3500',
        #[\SensitiveParameter]
        public ?string $apiToken = null,
    ) {}

    /**
     * - HTTP: `DAPR_HTTP_ENDPOINT` (such as `https://dapr.example.com`), otherwise `http://localhost:$DAPR_HTTP_PORT`
     *   (default 3500).
     * - `DAPR_API_TOKEN`, sent on every call when set.
     */
    public static function fromEnvironment(): self
    {
        return new self(httpEndpoint: self::httpEndpoint(), apiToken: self::env('DAPR_API_TOKEN'));
    }

    private static function httpEndpoint(): string
    {
        $endpoint = self::env('DAPR_HTTP_ENDPOINT');

        return $endpoint !== null
            ? rtrim($endpoint, '/')
            : 'http://localhost:' . (self::env('DAPR_HTTP_PORT') ?? '3500');
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }
}
