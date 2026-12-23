<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Tests\Fixtures\AppCallback\CallbackLogger;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class CallbackTestCase extends TestCase
{
    protected CallbackLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new CallbackLogger();
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     */
    protected function handler(?callable $configure = null): DaprAppHandler
    {
        $builder = new DaprAppBuilder()->logger($this->logger);
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, string $body = '', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $path, $headers, $body);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
