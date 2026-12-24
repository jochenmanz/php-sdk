<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Client\DaprClient;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\WorkflowTester;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use DI\Container;
use Generator;
use Dapr\Tests\Fixtures\Laravel\Application;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application as Console;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class BridgeChargeActivity
{
    public function __invoke(mixed $context, mixed $input): string
    {
        return "charged {$input}";
    }
}

final readonly class BridgeOrderActivity
{
    public function __construct(
        private DaprClient $dapr,
    ) {}

    public function __invoke(mixed $context, string $order): void
    {
        $this->dapr->pubsub->publish('pubsub', 'orders', $order);
    }
}

/**
 * Workflows and activities from the configuration of the framework bridges, or created through a container.
 */
class WorkflowBridgeTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const array NAMES = ['workflows' => ['check-out' => 'app.missing-is-found-late'], 'activities' => ['charge-card' => 'app.charge']];

    public function testSymfonyRunsTheConfiguredActivities(): void
    {
        $config = ['workflows' => ['check-out' => 'app.charge'], 'activities' => ['charge-card' => 'app.charge']];
        $kernel = $this->kernel($config);
        try {
            $kernel->boot();
            $this->assertRunsTheActivity($kernel->getContainer()->get('test.handler'));
        } finally {
            $kernel->cleanUp();
        }
    }

    public function testSymfonyFailsTheBuildForAServiceThatDoesNotExist(): void
    {
        $kernel = $this->kernel(self::NAMES);
        try {
            $this->expectExceptionMessage('app.missing-is-found-late');
            $kernel->boot();
        } finally {
            $kernel->cleanUp();
        }
    }

    public function testLaravelRunsTheConfiguredActivities(): void
    {
        $app = $this->laravel(['activities' => ['charge-card' => 'app.charge']]);
        $app->bind('app.charge', static fn(): BridgeChargeActivity => new BridgeChargeActivity());

        $this->assertRunsTheActivity($app->make(DaprAppHandler::class));
    }

    public function testARegistryOfAPlainAppTakesTheDependenciesOfAnActivityFromTheContainer(): void
    {
        $sidecar = new FakeSidecar();
        $container = new Container([DaprClient::class => $sidecar->client()]);
        $registry = new Registry(new Psr11ObjectFactory($container))
            ->workflow('Order', static fn(WorkflowContext $ctx, string $order): Generator => yield $ctx->callActivity('Send', $order))
            ->activity('Send', BridgeOrderActivity::class);

        new WorkflowTester($registry)->start('Order', 'order-1');

        self::assertSame('order-1', $sidecar->published('orders')[0]->data);
    }

    public function testAnAppWithoutWorkflowsHasNoRouteForThem(): void
    {
        $handler = $this->laravel([])->make(DaprAppHandler::class);

        self::assertSame(404, $handler->handle(new ServerRequest('POST', HttpExecutor::PATH))->getStatusCode());
    }

    public function testBothFrameworksAcceptVersions(): void
    {
        $workflows = ['check-out' => ['v1' => 'app.charge', 'v-2' => 'app.charge'], 'plain' => 'app.charge'];
        $kernel = $this->kernel(['workflows' => $workflows]);
        try {
            $kernel->boot();
            $registry = $kernel->getContainer()->get('test.registry');
            self::assertSame(['v-2', null], [$registry->handlers()->currentVersion('check-out'), $registry->handlers()->currentVersion('plain')]);
            self::assertIsCallable($registry->handlers()->workflow('check-out', 'v1'));
        } finally {
            $kernel->cleanUp();
        }
        $registry = $this->laravel(['workflows' => $workflows])->make(Registry::class);
        self::assertSame(['v-2', null], [$registry->handlers()->currentVersion('check-out'), $registry->handlers()->currentVersion('plain')]);
    }

    #[DataProvider('invalidHandlers')]
    public function testLaravelRefusesHandlersWithoutANameOrClass(array $config, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("dapr.{$key} must map names");

        $this->laravel($config)->make(Registry::class);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidHandlers(): iterable
    {
        yield 'list instead of map' => [['workflows' => ['app.charge']], 'workflows'];
        yield 'no version' => [['workflows' => ['charge' => []]], 'workflows'];
        yield 'invalid version' => [['workflows' => ['charge' => ['v1' => 1]]], 'workflows'];
        yield 'non-string class name' => [['activities' => ['charge' => 1]], 'activities'];
        yield 'non-array value' => [['activities' => 'charge'], 'activities'];
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['dapr:workflows'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['dapr:topics'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['dapr:actors'])]
    public function testTheSymfonyCommandsCheckTheirOptions(string $name): void
    {
        $kernel = $this->kernel(['activities' => ['charge-card' => 'app.charge']]);
        try {
            $kernel->boot();
            $console = new Console();
            $console->addCommand($kernel->getContainer()->get('test.command'));
            $console->addCommand($kernel->getContainer()->get('test.topics'));
            $console->addCommand($kernel->getContainer()->get('test.actors'));
            $command = new CommandTester($console->find($name));

            $this->expectException(InvalidArgumentException::class);
            $command->execute(['--concurrency' => 'many']);
        } finally {
            $kernel->cleanUp();
        }
    }

    private function assertRunsTheActivity(object $handler): void
    {
        self::assertInstanceOf(DaprAppHandler::class, $handler);
        $item = new Codec()->encode('WorkItem', ['activityRequest' => [
            'name' => 'charge-card',
            'taskId' => 1,
            'input' => ['value' => '"7"'],
        ]]);
        putenv('APP_API_TOKEN=secret');
        $response = $handler->handle(new ServerRequest('POST', HttpExecutor::PATH, [
            'dapr-api-token' => 'secret',
            WorkItemSignature::HEADER => WorkItemSignature::of($item, 'secret'),
        ], $item));

        self::assertSame(
            ['value' => '"charged 7"'],
            new Codec()->decode('ActivityResponse', (string) $response->getBody())['result'],
        );
    }

    private function laravel(array $dapr): Application
    {
        $app = new Application(['dapr' => $dapr]);
        new DaprServiceProvider($app)->register();
        $app->instance(\Psr\Log\LoggerInterface::class, new \Psr\Log\NullLogger());

        return $app;
    }

    private function kernel(array $dapr): SymfonyBridgeKernel
    {
        return new SymfonyBridgeKernel($dapr, static function (ContainerBuilder $container): void {
            $container->register('app.charge', BridgeChargeActivity::class);
            $container->setAlias('test.handler', DaprAppHandler::class)->setPublic(true);
            $container->setAlias('test.registry', Registry::class)->setPublic(true);
            $container->setAlias('test.command', \Dapr\Bridge\Symfony\Internal\Console\RunWorkflows::class)->setPublic(true);
            $container->setAlias('test.topics', \Dapr\Bridge\Symfony\Internal\Console\RunTopics::class)->setPublic(true);
            $container->setAlias('test.actors', \Dapr\Bridge\Symfony\Internal\Console\RunActors::class)->setPublic(true);
        });
    }
}
