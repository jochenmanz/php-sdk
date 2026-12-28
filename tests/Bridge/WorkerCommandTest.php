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
use Dapr\Tests\Mocks\WebServer;
use Dapr\Workflow\ActivityContext;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /** What a leak has left behind. */
    public static string $leaked = '';

    /** @var array<string, mixed>|null what each piece of work found in the context of the log */
    public static ?array $logContexts = null;

    public ?string $name = null;

    public function serve(string $name): void
    {
        if ($name === 'leak') {
            self::$leaked = str_repeat('x', 32 * 1024 * 1024);
        }
        self::$found[] = $this->name;
        if (self::$logContexts !== null) {
            self::$logContexts[] = Log::sharedContext();
            Log::shareContext(['customer' => $name]);
        }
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

    /** Compiling its container takes a second, so the tests share it. */
    private static ?SymfonyFrameworkKernel $kernel = null;

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$kernel?->cleanUp();
        self::$kernel = null;
        parent::tearDownAfterClass();
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Customer::$found = [];
        Customer::$kept = [];
        Customer::$leaked = '';
        Customer::$logContexts = null;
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
        Customer::$logContexts = [];
        $laravel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $this->serve($command, ['a', 'b', 'c'], static fn(): int => $laravel->call($command, ['--concurrency' => '1']));

        self::assertSame([null, null, null], Customer::$found);
        self::assertSame([[], [], []], Customer::$logContexts);
    }

    public function testWorkInProgressKeepsItsServices(): void
    {
        $this->runInSymfony('dapr:workflows', ['slow', 'fast'], concurrency: 2);

        self::assertContains('slow: fast', Customer::$kept, 'Both share the service, and nothing resets it below the slow one');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function commandsOfBothFrameworks(): iterable
    {
        foreach (array_keys(self::COMMANDS) as $command) {
            yield "{$command} of Symfony" => [$command, true];
            yield "{$command} of Laravel" => [$command, false];
        }
    }

    #[DataProvider('commandsOfBothFrameworks')]
    public function testADispatchingCommandLeavesTheWorkToTheWebServer(string $command, bool $isSymfony): void
    {
        $seen = (string) tempnam(sys_get_temp_dir(), 'worker');
        $server = WebServer::start(__DIR__ . '/../Fixtures/worker-app.php', ['APP_API_TOKEN' => 'secret', 'SEEN' => $seen]);
        putenv('APP_API_TOKEN=secret');
        try {
            $this->withCommand($command, $isSymfony, fn(\Closure $run) => $this->serve($command, ['a', 'b'], static fn(): int => $run([
                '--dispatch' => $server->url,
                '--concurrency' => '1',
            ])));
            self::assertSame("a\nb\n", file_get_contents($seen));
        } finally {
            $server->stop();
            unlink($seen);
        }

        self::assertSame([], Customer::$found, 'Nothing of it ran in the process of the worker');
    }

    #[TestWith(['dapr:topics', 2])]
    #[TestWith(['dapr:actors', 1])]
    public function testOnlyAnEventIsRepeatedWhenTheWebServerGoesAway(string $command, int $times): void
    {
        $seen = (string) tempnam(sys_get_temp_dir(), 'worker');
        $server = WebServer::start(__DIR__ . '/../Fixtures/worker-app.php', ['SEEN' => $seen]);
        try {
            $this->withCommand($command, false, fn(\Closure $run) => $this->serve($command, ['restart'], static fn(): int => $run([
                '--dispatch' => $server->url,
            ])));
            self::assertSame($times, substr_count((string) file_get_contents($seen), 'restart'), 'An actor may have changed something already');
        } finally {
            $server->stop();
            unlink($seen);
        }
    }

    /** @return iterable<string, array{string, bool, array<string, string>, string}> the options, and what the worker objects to */
    public static function invalidOptions(): iterable
    {
        foreach (self::commandsOfBothFrameworks() as $name => [$command, $isSymfony]) {
            [$time, $memory] = $isSymfony ? ['--time-limit', '--memory-limit'] : ['--max-time', '--memory'];
            $url = ['--dispatch' => 'http://127.0.0.1:1'];
            yield "{$name}, no concurrency" => [$command, $isSymfony, ['--concurrency' => '0'], 'must be at least 1'];
            yield "{$name}, no concurrency on the web server" => [$command, $isSymfony, ['--concurrency' => '0', ...$url], 'must be at least 1'];
            yield "{$name}, time" => [$command, $isSymfony, [$time => 'long'], 'The time limit must be a number'];
            yield "{$name}, memory" => [$command, $isSymfony, [$memory => 'much'], 'The memory limit must be a number'];
        }
        yield 'negative time' => ['dapr:topics', true, ['--time-limit' => '-1'], 'The time limit must be a number'];
        yield 'negative memory' => ['dapr:topics', false, ['--memory' => '-1'], 'The memory limit must be a number'];
        yield 'memory in a unit that PHP does not know' => ['dapr:topics', true, ['--memory-limit' => '64X'], 'The memory limit must be a number'];
        yield 'memory with a unit where megabytes are meant' => ['dapr:topics', false, ['--memory' => '64M'], 'without a unit'];
        yield 'small letter as the unit' => ['dapr:topics', true, ['--memory-limit' => '1m'], 'memory limit of 1m'];
        yield 'concurrency that is not a number' => ['dapr:workflows', true, ['--concurrency' => 'many'], 'must be a number'];
        yield 'workflows on a web server without a token' => ['dapr:workflows', true, $url, 'Set APP_API_TOKEN'];
        // The worker would end before it has done anything, again and again.
        yield 'memory that the app uses already' => ['dapr:topics', false, ['--memory' => '1'], 'memory limit of 1M'];
    }

    /** @param array<string, string> $options */
    #[DataProvider('invalidOptions')]
    public function testACommandRefusesAnOptionThatCannotWork(string $command, bool $isSymfony, array $options, string $message): void
    {
        putenv(str_contains($message, 'APP_API_TOKEN') ? 'APP_API_TOKEN' : 'APP_API_TOKEN=secret');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->withCommand($command, $isSymfony, static fn(\Closure $run) => $run($options));
    }

    #[DataProvider('commandsOfBothFrameworks')]
    public function testAWorkerThatReachesItsMemoryLimitReportsItsWorkAndTakesNoMore(string $command, bool $isSymfony): void
    {
        $this->withCommand($command, $isSymfony, function (\Closure $run) use ($command, $isSymfony): void {
            $answers = $this->serveUntilTheWorkerEnds($command, ['leak', 'b', 'c'], static function () use ($run, $isSymfony): int {
                $limit = memory_get_usage(true) + (24 * 1024 * 1024);

                return $run([
                    '--concurrency' => '1',
                    ...$isSymfony ? ['--memory-limit' => (string) $limit] : ['--memory' => (string) intdiv($limit, 1024 * 1024)],
                ]);
            });

            self::assertSame(['leak: leak'], Customer::$kept);
            self::assertSame(1, $answers);
        });
    }

    public function testAWorkerEndsAtItsTimeLimit(): void
    {
        $this->withCommand('dapr:workflows', false, function (\Closure $run): void {
            self::assertSame(1, $this->serveUntilTheWorkerEnds('dapr:workflows', ['a'], static fn(): int => $run(['--max-time' => '1'])));
        });
    }

    /**
     * @param list<string> $names of the work that waits for the worker
     * @param \Closure(): int $run
     *
     * @return int how many of them the worker has reported
     */
    private function serveUntilTheWorkerEnds(string $command, array $names, \Closure $run): int
    {
        $answers = 0;
        $work = null;
        $sidecar = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path) use (
            $command,
            $names,
            &$answers,
            &$work,
        ): void {
            if ($work === null && !str_ends_with($path, '/Hello')) {
                $work = $stream;
                $server->respond($stream, ...self::messages($command, $names));

                return;
            }
            $answers += str_ends_with($path, '/Hello') ? 0 : 1;
            if ($stream !== $work) {
                $server->respond($stream, '');
                $server->end($stream);
            }
        }, onFinish: static function (GrpcServer $server, int $stream) use ($command, &$work): void {
            // A workflow worker sends nothing on this stream, so it has finished its side from the start.
            if ($stream === $work && $command !== 'dapr:workflows') {
                $server->end($stream, 2, 'EOF');
            }
        });
        putenv("DAPR_GRPC_ENDPOINT=127.0.0.1:{$sidecar->port}");
        self::assertSame(0, $run());

        return $answers;
    }

    /**
     * @param list<string> $names
     */
    private function runInSymfony(string $command, array $names, int $concurrency = 1): void
    {
        $this->withCommand($command, true, fn(\Closure $run) => $this->serve(
            $command,
            $names,
            static fn(): int => $run(['--concurrency' => (string) $concurrency]),
        ));
    }

    /** @param \Closure(\Closure(array<string, string>): int): mixed $test gets what runs the command with some options */
    private function withCommand(string $command, bool $isSymfony, \Closure $test): void
    {
        if (!$isSymfony) {
            $laravel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
            $test(static fn(array $options): int => $laravel->call($command, $options));

            return;
        }
        $kernel = self::$kernel ??= self::kernel();
        try {
            $kernel->boot();
            $tester = new CommandTester($kernel->getContainer()->get("test.{$command}"));
            $test($tester->execute(...));
        } finally {
            $kernel->shutdown(); // the next boot loads the same container again, with new services
        }
    }

    private static function kernel(): SymfonyFrameworkKernel
    {
        return new SymfonyFrameworkKernel([...self::config(), 'transports' => ['cache' => true]], static function (ContainerBuilder $container): void {
            $container->register(Customer::class, Customer::class);
            // Nothing of the app refers to the registry, as in an app that only injects the entity manager.
            $container->register('doctrine', CustomerRegistry::class)->setPublic(true)->setArguments([new Reference(Customer::class)])->addTag(
                'kernel.reset',
                ['method' => 'reset'],
            );
            foreach ([CustomerTopicHandler::class, CustomerActivity::class] as $handler) {
                $container->register($handler, $handler)->setAutowired(true)->setAutoconfigured(true);
            }
            foreach (self::COMMANDS as $command => $class) {
                $container->setAlias("test.{$command}", $class)->setPublic(true);
            }
        });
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
