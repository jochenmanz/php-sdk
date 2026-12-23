<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Environment;

final readonly class SidecarConfig
{
    public function __construct(
        public string $httpEndpoint = 'http://localhost:3500',
        #[\SensitiveParameter]
        public ?string $apiToken = null,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(httpEndpoint: self::httpEndpoint(), apiToken: Environment::get('DAPR_API_TOKEN'));
    }

    private static function httpEndpoint(): string
    {
        $endpoint = Environment::get('DAPR_HTTP_ENDPOINT');

        return $endpoint !== null
            ? rtrim($endpoint, '/')
            : 'http://localhost:' . (Environment::get('DAPR_HTTP_PORT') ?? '3500');
    }
}
