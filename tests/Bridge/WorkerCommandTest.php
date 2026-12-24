<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Bridge\Symfony\Internal\Console\RunActors;
use Dapr\Bridge\Symfony\Internal\Console\RunTopics;
use Dapr\Bridge\Symfony\Internal\Console\RunWorkflows;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\Codec;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\Symfony\SymfonyFrameworkKernel;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\ActivityContext;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ResetInterface;

/** Stands for a service that remembers something, such as Doctrine's entity manager or the customer of an event. */
final class Customer
{
    /** @var list<?string> what each piece of work found when it began */
    public static array $found = [];

    /** @var list<?string> what each piece of work found when it ended */
    public static array $kept = [];

    public ?string $name = null;

    public function serve(string $name): void
    {
        self::$found[] = $this->name;
        $this->name = $name;
        Concurrent::delay($name === 'slow' ? 0.05 : 0.0);
        self::$kept[] = "{$name}: {$this->name}";
    }
}

/** Resets another service, as Doctrine's registry does with its entity managers. */
final readonly class CustomerRegistry implements ResetInterface
{
    public function __construct(
        private Customer $customer,
    ) {}

    #[\Override]
    public function reset(): void
    {
        $this->customer->name = null;
    }
}

#[Subscription('pubsub', 'orders')]
final readonly class CustomerTopicHandler implements TopicHandler
{
    public function __construct(
        private Customer $customer,
    ) {}

    #[\Override]
    public function handle(TopicEvent $event): null
    {
        $this->customer->serve($event->event->id);

        return null;
    }
}

final readonly class CustomerActivity
{
    public function __construct(
        private Customer $customer,
    ) {}

    public function __invoke(ActivityContext $context, string $name): void
    {
        $this->customer->serve($name);
    }
}

#[ActorInterface]
interface CustomerActorApi
{
    public function serve(string $name): void;
}

final class CustomerActor extends Actor implements CustomerActorApi
{
    public function __construct(
        private readonly Customer $customer,
    ) {}

    #[\Override]
    public function serve(string $name): void
    {
        $this->customer->serve($name);
    }
}

/**
 * The worker commands of the bridges with a sidecar that sends them work.
 */
final class WorkerCommandTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const array COMMANDS = [
        'dapr:topics' => RunTopics::class,
        'dapr:workflows' => RunWorkflows::class,
        'dapr:actors' => RunActors::class,
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Customer::$found = [];
        Customer::$kept = [];
    }

    /** @return iterable<string, array{string}> */
    public static function commands(): iterable
    {
        foreach (array_keys(self::COMMANDS) as $command) {
            yield $command => [$command];
        }
    }

    #[DataProvider('commands')]
    public function testSymfonyResetsTheServicesAfterEachPieceOfWork(string $command): void
    {
        $this->runInSymfony($command, ['a', 'b', 'c']);

        self::assertSame([null, null, null], Customer::$found);
    }

    #[DataProvider('commands')]
    public function testLaravelForgetsScopedServicesAfterEachPieceOfWork(string $command): void
    {
        $this->app->scoped(Customer::class);
        $laravel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $this->serve($command, ['a', 'b', 'c'], static fn(): int => $laravel->call($command, ['--concurrency' => '1']));

        self::assertSame([null, null, null], Customer::$found);
    }

    public function testWorkInProgressKeepsItsServices(): void
    {
        $this->runInSymfony('dapr:workflows', ['slow', 'fast'], concurrency: 2);

        self::assertContains('slow: fast', Customer::$kept, 'Both share the service, and nothing resets it below the slow one');
    }

    /**
     * @param list<string> $names
     */
    private function runInSymfony(string $command, array $names, int $concurrency = 1): void
    {
        $kernel = new SymfonyFrameworkKernel([...self::config(), 'transports' => ['cache' => true]], static function (ContainerBuilder $container) use ($command): void {
            $container->register(Customer::class, Customer::class);
            // Nothing of the app refers to the registry, as in an app that only injects the entity manager.
            $container->register('doctrine', CustomerRegistry::class)->setPublic(true)->setArguments([new Reference(Customer::class)])->addTag(
                'kernel.reset',
                ['method' => 'reset'],
            );
            foreach ([CustomerTopicHandler::class, CustomerActivity::class] as $handler) {
                $container->register($handler, $handler)->setAutowired(true)->setAutoconfigured(true);
            }
            $container->setAlias('test.command', self::COMMANDS[$command])->setPublic(true);
        });
        try {
            $kernel->boot();
            $tester = new CommandTester($kernel->getContainer()->get('test.command'));
            $this->serve($command, $names, static fn(): int => $tester->execute(['--concurrency' => (string) $concurrency]));
        } finally {
            $kernel->cleanUp();
        }
    }

    /**
     * Runs the command until the sidecar has sent work for all names and refuses to go on.
     *
     * @param list<string> $names
     * @param \Closure(): int $run
     */
    private function serve(string $command, array $names, \Closure $run): void
    {
        $answers = 0;
        $work = null;
        $sidecar = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path) use (
            $command,
            $names,
            &$answers,
            &$work,
        ): void {
            if (str_ends_with($path, '/Hello')) {
                $server->respond($stream, '');
                $server->end($stream);

                return;
            }
            if ($work === null) {
                $work = $stream;
                $server->respond($stream, ...self::messages($command, $names));

                return;
            }
            if ($stream !== $work) {
                $server->respond($stream, '');
                $server->end($stream);
            }
            if (++$answers === count($names)) {
                $server->end($work, 16, 'enough');
            }
        });
        putenv("DAPR_GRPC_ENDPOINT=127.0.0.1:{$sidecar->port}");
        try {
            $run();
            self::fail('The worker must end when the sidecar refuses it');
        } catch (GrpcException $refused) {
            self::assertStringContainsString('enough', $refused->getMessage());
        }
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function messages(string $command, array $names): array
    {
        $codec = new Codec();

        return match ($command) {
            'dapr:workflows' => array_map(static fn(string $name): string => $codec->encode('WorkItem', [
                'activityRequest' => ['name' => 'Serve', 'taskId' => 1, 'input' => ['value' => json_encode($name)]],
                'completionToken' => $name,
            ]), $names),
            'dapr:topics' => array_map(
                static fn(array $message): string => $codec->encode('SubscribeTopicEventsResponseAlpha1', $message),
                [['initial_response' => []], ...array_map(static fn(string $name): array => ['event_message' => [
                    'id' => $name,
                    'source' => 'shop',
                    'type' => 'order',
                    'spec_version' => '1.0',
                    'data_content_type' => 'application/json',
                    'data' => '1',
                    'topic' => 'orders',
                    'pubsub_name' => 'pubsub',
                ]], $names)],
            ),
            'dapr:actors' => array_map(
                static fn(array $message): string => $codec->encode('SubscribeActorEventsResponseAlpha1', $message),
                [['initial_response' => []], ...array_map(static fn(string $name): array => ['invoke_request' => [
                    'id' => $name,
                    'actor_type' => 'Customer',
                    'actor_id' => $name,
                    'method' => 'serve',
                    'data' => json_encode($name),
                ]], $names)],
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        return [
            'activities' => ['Serve' => CustomerActivity::class],
            'actors' => [['class' => CustomerActor::class, 'type' => 'Customer']],
        ];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [DaprServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        $app['config']->set('dapr', [...self::config(), 'subscriptions' => [CustomerTopicHandler::class]]);
    }
}
