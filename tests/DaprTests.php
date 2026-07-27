<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dapr\Actors\Generators\FileGenerator;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Deserialization\IDeserializer;
use Dapr\Mocks\MockedHttpClientContainer;
use Dapr\Serialization\ISerializer;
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

/**
 * Class DaprTests
 */
// @mago-expect lint:too-many-methods — test base class with assertion helpers
abstract class DaprTests extends TestCase
{
    private Container $container;

    /**
     * @throws Exception
     */
    public function setUp(): void
    {
        $this->createBuilder();
    }

    /**
     * @param array $config
     */
    protected function createBuilder(array $config = []): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . '/../src/config.php');
        $builder->addDefinitions(
            ['dapr.log.level' => LogLevel::EMERGENCY]
        );
        $builder->addDefinitions($config);
        $this->container = $builder->build();
    }

    /**
     * @throws DependencyException
     * @throws NotFoundException
     */
    // @mago-expect lint:no-redundant-method-override — explicit for clarity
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
            $this->assertTrue($request->hasHeader($name), 'Request does not have ' . $name);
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
        array|null &$history = null
    ): MockedHttpClientContainer {
        $container = new MockedHttpClientContainer();
        $container->mock = new MockHandler($responseQueue);
        $history = Middleware::history($container->history);
        $container->handlerStack = HandlerStack::create($container->mock);
        $container->handlerStack->push($history);
        $container->client = new \GuzzleHttp\Client(['handler' => $container->handlerStack]);
        $history = &$container->history;
        return $container;
    }

    protected function getLastRequest(MockedHttpClientContainer $stack): \GuzzleHttp\Psr7\Request {
        static $map = null;
        if($map === null) {
            $map = new WeakMap();
        }
        $current = $map[$stack] ?? 0;
        $request = $stack->history[$current++]['request'];
        $map[$stack] = $current;
        return $request;
    }

    protected function getNewActorHandler(Client $httpClient): ActorHandler
    {
        return new ActorHandler(
            $httpClient,
            $this->container->get(ISerializer::class),
            $this->container->get(IDeserializer::class),
            new PromiseHandler(),
        );
    }

    protected function getNewStateHandler(Client $httpClient): StateHandler
    {
        return new StateHandler(
            $httpClient,
            $this->container->get(ISerializer::class),
            $this->container->get(IDeserializer::class),
            new PromiseHandler(),
        );
    }

    protected function getNewPubSubHandler(Client $httpClient): \Dapr\Client\Handlers\PubSubHandler
    {
        return new \Dapr\Client\Handlers\PubSubHandler(
            $httpClient,
            $this->container->get(ISerializer::class),
            $this->container->get(IDeserializer::class),
            new PromiseHandler(),
        );
    }

    protected function getNewSecretsHandler(Client $httpClient): \Dapr\Client\Handlers\SecretsHandler
    {
        return new \Dapr\Client\Handlers\SecretsHandler(
            $httpClient,
            $this->container->get(ISerializer::class),
            $this->container->get(IDeserializer::class),
            new PromiseHandler(),
        );
    }

    protected function getNewWorkflowHandler(Client $httpClient): \Dapr\Client\Handlers\WorkflowHandler
    {
        return new \Dapr\Client\Handlers\WorkflowHandler(
            $httpClient,
            $this->container->get(ISerializer::class),
            $this->container->get(IDeserializer::class),
            new PromiseHandler(),
        );
    }

    protected function getNewSidecarHandler(Client $httpClient): \Dapr\Client\Handlers\SidecarHandler
    {
        return new \Dapr\Client\Handlers\SidecarHandler($httpClient);
    }

    /**
     * Resolve a service from the container.
     *
     * @template T
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function resolve(string $id): mixed
    {
        return $this->container->get($id);
    }

    /**
     * Create an instance without registering it in the container.
     *
     * @template T
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function make(string $id, array $parameters = []): mixed
    {
        return $this->container->make($id, $parameters);
    }

    /**
     * Override a binding in the container.
     *
     * @param string $id
     * @param mixed  $definition
     */
    protected function setOverride(string $id, mixed $definition): void
    {
        $this->container->set($id, $definition);
    }

    /**
     * Generate a proxy file for the given actor interface.
     */
    protected function generateActorProxyFile(string $interface, ?string $overrideType = null): \Nette\PhpGenerator\PhpFile
    {
        return FileGenerator::generate($interface, $this->container, $overrideType);
    }
}
