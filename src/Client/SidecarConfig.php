<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Environment;
use Dapr\Helpers\Internal\Secret;

final readonly class SidecarConfig implements \JsonSerializable
{
    public function __construct(
        public string $httpEndpoint = 'http://localhost:3500',
        #[\SensitiveParameter]
        public ?string $apiToken = null,
        public string $grpcEndpoint = 'localhost:50001',
    ) {}

    /**
     * Loggers write objects as JSON, so this hides the token too.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @param string|int|null $httpPort port of the sidecar on localhost; `null` or empty takes it from the environment too
     */
    public static function fromEnvironment(string|int|null $httpPort = null): self
    {
        return new self(
            httpEndpoint: $httpPort === null || $httpPort === ''
                ? self::httpEndpoint()
                : "http://localhost:{$httpPort}",
            apiToken: Environment::get('DAPR_API_TOKEN'),
            grpcEndpoint: Environment::get('DAPR_GRPC_ENDPOINT')
            ?? 'localhost:' . (Environment::get('DAPR_GRPC_PORT') ?? '50001'),
        );
    }

    private static function httpEndpoint(): string
    {
        $endpoint = Environment::get('DAPR_HTTP_ENDPOINT');

        return $endpoint !== null
            ? rtrim($endpoint, '/')
            : 'http://localhost:' . (Environment::get('DAPR_HTTP_PORT') ?? '3500');
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [...get_object_vars($this), 'apiToken' => Secret::hide($this->apiToken)];
    }
}
