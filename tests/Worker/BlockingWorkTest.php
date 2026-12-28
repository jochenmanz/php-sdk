<?php

declare(strict_types=1);

namespace Dapr\Tests\Worker;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorWorker;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\SidecarConfig;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\TopicWorker;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[ActorInterface]
interface Till
{
    public function charge(): string;
}

final class TillActor extends Actor implements Till
{
    public static ?Closure $charge = null;

    #[\Override]
    public function charge(): string
    {
        return (self::$charge ?? throw new \LogicException())();
    }
}

final class BlockingWorkTest extends TestCase
{
    /** Only when PHP starts can a function be switched off. */
    private const string WITHOUT_SECOND_PROCESS = <<<'PHP'
        require $argv[1];
        $sidecar = new Dapr\Tests\Mocks\GrpcListener(onMessage: static function ($server, int $stream, string $path): void {
            if (str_ends_with($path, 'GetWorkItems')) {
                $server->respond($stream, new Dapr\Grpc\Internal\Codec()->encode('WorkItem', ['activityRequest' => ['name' => 'Charge']]));

                return;
            }
            $server->respond($stream, '');
            $server->end($stream);
        });
        $worker = null;
        $registry = new Dapr\Workflow\Registry()->activity('Charge', static function () use (&$worker): void {
            echo 'charged';
            $worker->stop();
        });
        $worker = Dapr\Workflow\WorkflowWorker::inProcess($registry, sidecar: new Dapr\Client\SidecarConfig(grpcEndpoint: "127.0.0.1:{$sidecar->port}"));
        $worker->run();
        PHP;

    /** Nobody could tell otherwise why Dapr repeats an activity without end. */
    public function testAWorkerThatMustNotBlockForLongSaysSoAndWorks(): void
    {
        $worker = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=proc_open', '-d', 'error_log=', '-d', 'log_errors=1', '-r', self::WITHOUT_SECOND_PROCESS, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [['null'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($worker);
        $output = stream_get_contents($pipes[1]);
        $log = (string) stream_get_contents($pipes[2]);
        proc_close($worker);

        self::assertSame('charged', $output, $log);
        self::assertStringContainsString('proc_open()', $log);
    }

    /** @return iterable<string, array{Closure(Closure(): string, SidecarConfig): (WorkflowWorker|TopicWorker|ActorWorker), string}> */
    public static function workers(): iterable
    {
        $logger = new NullLogger();
        yield 'activity' => [static fn(Closure $charge, SidecarConfig $sidecar): WorkflowWorker => WorkflowWorker::inProcess(
            new Registry()->activity('Charge', $charge),
            sidecar: $sidecar,
            logger: $logger,
        ), '"receipt"'];
        yield 'event' => [static fn(Closure $charge, SidecarConfig $sidecar): TopicWorker => TopicWorker::inProcess(
            new DaprAppBuilder()->topic(new Subscription('pubsub', 'orders'), static function () use ($charge): void {
                $charge();
            })->build(),
            sidecar: $sidecar,
            logger: $logger,
        ), 'order-1'];
        yield 'actor call' => [static function (Closure $charge, SidecarConfig $sidecar) use ($logger): ActorWorker {
            TillActor::$charge = $charge;

            return ActorWorker::inProcess(
                new DaprAppBuilder()->actors(['Till' => TillActor::class])->build(),
                sidecar: $sidecar,
                logger: $logger,
            );
        }, 'receipt'];
    }

    /**
     * The sidecar would otherwise close the connection, lose the result, and charge the customer again and again.
     *
     * @param Closure(Closure(): string, SidecarConfig): (WorkflowWorker|TopicWorker|ActorWorker) $create
     */
    #[DataProvider('workers')]
    public function testWorkThatBlocksForLongRunsOnceAndItsResultArrives(Closure $create, string $result): void
    {
        $sidecar = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/pinging-sidecar.php'], [['null'], ['pipe', 'w']], $pipes);
        self::assertIsResource($sidecar);
        $port = (int) fgets($pipes[1]);
        $charged = 0;
        $worker = null;
        $worker = $create(static function () use (&$charged, &$worker): string {
            $charged++;
            usleep(1_200_000); // longer than the patience of the sidecar
            $worker?->stop();

            return 'receipt';
        }, new SidecarConfig(grpcEndpoint: "127.0.0.1:{$port}"));

        $worker->run();

        self::assertStringContainsString($result, (string) stream_get_contents($pipes[1]));
        self::assertSame(1, $charged);
        proc_close($sidecar);
    }
}
