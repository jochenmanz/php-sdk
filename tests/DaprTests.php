<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Mocks\MockedHttpClientContainer;
use DI\Container;
use DI\ContainerBuilder;
use DI\DependencyException;
use DI\NotFoundException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

abstract class DaprTests extends TestCase
{
    private ?Container $container = null;

    public function setUp(): void
    {
    }

    protected function createBuilder(array $config = []): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/../examples/config.php');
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
        $container->mock = new MockHandler($responseQueue);
        $history = Middleware::history($container->history);
        $container->handlerStack = HandlerStack::create($container->mock);
        $container->handlerStack->push($history);
        $container->client = new Client(['handler' => $container->handlerStack]);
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

    protected function getNewActorHandler(Client $httpClient): ActorHandler
    {
        return new ActorHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient), new ReentrancyTokenContext());
    }

    protected function getNewStateHandler(Client $httpClient): StateHandler
    {
        return new StateHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewPubSubHandler(Client $httpClient): \Dapr\Client\Handlers\PubSubHandler
    {
        return new \Dapr\Client\Handlers\PubSubHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewSecretsHandler(Client $httpClient): \Dapr\Client\Handlers\SecretsHandler
    {
        return new \Dapr\Client\Handlers\SecretsHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewWorkflowHandler(Client $httpClient): \Dapr\Client\Handlers\WorkflowHandler
    {
        return new \Dapr\Client\Handlers\WorkflowHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewSidecarHandler(Client $httpClient): \Dapr\Client\Handlers\SidecarHandler
    {
        return new \Dapr\Client\Handlers\SidecarHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewConfigurationHandler(Client $httpClient): ConfigurationHandler
    {
        return new ConfigurationHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewLockHandler(Client $httpClient): LockHandler
    {
        return new LockHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
    }

    protected function getNewMetadataHandler(Client $httpClient): MetadataHandler
    {
        return new MetadataHandler(new \Dapr\Client\Transport\GuzzleTransport($httpClient));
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
