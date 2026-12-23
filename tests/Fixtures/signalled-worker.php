<?php

declare(strict_types=1);

/*
 * Runs workers and signals its own process. WorkflowWorkerTest checks the output and how the process ends.
 */

use Dapr\Concurrency\Concurrent;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Mocks\GrpcServer;
use Dapr\Workflow\Runtime\LocalExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkItemLoop;
use Psr\Log\NullLogger;

require __DIR__ . '/../../vendor/autoload.php';

$servers = [];
$worker = static function (Closure $activity) use (&$servers): WorkItemLoop {
    $servers[] = $server = new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
        if (str_ends_with($path, 'GetWorkItems')) {
            $server->respond($stream, new Codec()->encode('WorkItem', ['activityRequest' => ['name' => 'Work', 'taskId' => 1]]));

            return;
        }
        $server->respond($stream, '');
        $server->end($stream);
    });

    return new WorkItemLoop(
        static fn(): Channel => new Channel($server->client),
        new LocalExecutor(new Registry()->activity('Work', $activity), new NullLogger()),
        1,
        new NullLogger(),
    );
};
$signal = static fn(): bool => posix_kill(posix_getpid(), SIGTERM);
$state = static fn(): string => json_encode([
    pcntl_signal_get_handler(SIGTERM) === SIG_DFL,
    pcntl_async_signals(),
], JSON_THROW_ON_ERROR);

$signalLater = static function (float $seconds): void {
    exec("(sleep {$seconds}; kill -TERM " . posix_getpid() . ') >/dev/null 2>&1 &');
};
$hang = static function () use ($signalLater): void {
    $signalLater(0.2);
    // No PHP code runs in here, so no handler does either
    $quiet = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    fread($quiet[0], 1);
};

match ($argv[1]) {
    // Repeats arrive at once and after the worker has finished; both belong to the first request
    'repeated' => $worker(static function () use ($signal, $signalLater): void {
        $signal();
        $signal();
        $signalLater(0.15);
    })->run(),
    'hanging' => $worker(static function () use ($signal, $hang): void {
        $signal();
        Concurrent::delay(0.7);
        $hang();
    })->run(),
    // As in a Symfony console application, which installs handlers for both signals
    'hanging with a previous handler' => (static function () use ($worker, $signal, $hang): void {
        pcntl_signal(SIGTERM, static function (): void {});
        $worker(static function () use ($signal, $hang): void {
            $signal();
            Concurrent::delay(0.7);
            $hang();
        })->run();
    })(),
    // The second worker starts while the first one drains, and gets a graceful stop of its own
    'overlapping' => $worker(static function () use ($signal, $worker): void {
        $signal();
        Concurrent::delay(0.7);
        $worker(static function () use ($signal): void {
            $signal();
            Concurrent::delay(0.1);
        })->run();
    })->run(),
    // A repeat of the first request must not stop a worker that started in between
    'overlapping at once' => $worker(static function () use ($signal, $worker): void {
        $signal();
        $second = null;
        $second = $worker(static function () use ($signal, &$second): void {
            $signal();
            echo new ReflectionProperty(\Dapr\Worker\Internal\StreamWorker::class, 'phase')->getValue(
                new ReflectionProperty(WorkItemLoop::class, 'worker')->getValue($second),
            )->name;
            $second?->stop();
        });
        $second->run();
    })->run(),
    // Once the second worker has ended, the next signal must end the first one again
    'hanging after an overlap' => $worker(static function () use ($signal, $worker, $hang): void {
        $signal();
        Concurrent::delay(0.7);
        $second = null;
        $second = $worker(static function () use (&$second): void {
            $second?->stop();
        });
        $second->run();
        $hang();
    })->run(),
};
usleep(200_000); // a late repeat would now meet the default handler
echo $state();
$signal();
echo 'survived';
