<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use Dapr\Tests\Mocks\MockTransport;
use DI\Container;
use DI\ContainerBuilder;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use WeakMap;

abstract class DaprTests extends TestCase
{
    private ?Container $container = null;

    public function setUp(): void
    {
    }

    protected function createBuilder(array $config = []): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/config.php');
        $builder->addDefinitions(['dapr.log.level' => LogLevel::EMERGENCY]);
        $builder->addDefinitions($config);
        $this->container = $builder->build();
    }

    public function tearDown(): void
    {
        parent::tearDown();
    }

    public function assertRequestMethod(string $expectedMethod, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($expectedMethod, $request->getMethod());
    }

    public function assertRequestUri(string $expectedUri, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($expectedUri, $request->getUri()->getPath());
    }

    public function assertRequestQueryString(string $expectedQuery, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($expectedQuery, $request->getUri()->getQuery());
    }

    public function assertRequestHasHeaders(array $expectedHeaders, \GuzzleHttp\Psr7\Request $request): void
    {
        foreach ($expectedHeaders as $name => $header) {
            $this->assertTrue($request->hasHeader($name), 'Request is missing header ' . $name);
            $actual = $request->getHeader($name);
            $this->assertTrue(in_array($header, $actual, strict: true), "Request missing '{$name}: {$header}', found '{$name}: {$actual[0]}'");
        }
    }

    public function assertRequestBody(string $body, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($body, $request->getBody()->getContents());
    }

    protected function deserialize(string $json): mixed
    {
        return json_decode($json, true);
    }

    protected function getHttpClientStack(
        array $responseQueue = [],
        array|null &$history = null,
    ): MockedHttpClientContainer {
        $container = new MockedHttpClientContainer();
        $container->client = new MockTransport($responseQueue, $container->history);
        $history = &$container->history;

        return $container;
    }

    protected function getLastRequest(MockedHttpClientContainer $stack): \GuzzleHttp\Psr7\Request
    {
        static $map = null;
        if ($map === null) {
            $map = new WeakMap();
        }
        $current = $map[$stack] ?? 0;
        $request = $stack->history[$current++]['request'];
        $map[$stack] = $current;

        return $request;
    }

    protected function getNewActorHandler(SidecarTransport $httpClient): ActorHandler
    {
        return new ActorHandler($httpClient, new ReentrancyTokenContext());
    }

    protected function getNewStateHandler(SidecarTransport $httpClient): StateHandler
    {
        return new StateHandler($httpClient);
    }

    protected function getNewPubSubHandler(SidecarTransport $httpClient): \Dapr\Client\Handlers\PubSubHandler
    {
        return new \Dapr\Client\Handlers\PubSubHandler($httpClient);
    }

    protected function getNewSecretsHandler(SidecarTransport $httpClient): \Dapr\Client\Handlers\SecretsHandler
    {
        return new \Dapr\Client\Handlers\SecretsHandler($httpClient);
    }

    protected function getNewWorkflowHandler(SidecarTransport $httpClient): \Dapr\Client\Handlers\WorkflowHandler
    {
        return new \Dapr\Client\Handlers\WorkflowHandler($httpClient);
    }

    protected function getNewSidecarHandler(SidecarTransport $httpClient): \Dapr\Client\Handlers\SidecarHandler
    {
        return new \Dapr\Client\Handlers\SidecarHandler($httpClient);
    }

    protected function getNewConfigurationHandler(SidecarTransport $httpClient): ConfigurationHandler
    {
        return new ConfigurationHandler($httpClient);
    }

    protected function getNewLockHandler(SidecarTransport $httpClient): LockHandler
    {
        return new LockHandler($httpClient);
    }

    protected function getNewMetadataHandler(SidecarTransport $httpClient): MetadataHandler
    {
        return new MetadataHandler($httpClient);
    }

    /**
     * @template T
     * @param class-string<T> $id
     * @return T
     */
    protected function resolve(string $id): mixed
    {
        return $this->container()->get($id);
    }

    /**
     * @template T
     * @param class-string<T> $id
     * @return T
     */
    protected function make(string $id, array $parameters = []): mixed
    {
        return $this->container()->make($id, $parameters);
    }

    protected function setOverride(string $id, mixed $definition): void
    {
        $this->container()->set($id, $definition);
    }

    private function container(): Container
    {
        if ($this->container === null) {
            $this->createBuilder();
        }
        return $this->container;
    }
}
