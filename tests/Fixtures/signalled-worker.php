<?php

declare(strict_types=1);

/*
 * Runs workers and signals its own process. WorkerSignalsTest checks the output and how the process ends.
 */

use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemLoop;
use Dapr\Workflow\Registry;
use Psr\Log\NullLogger;

require __DIR__ . '/../../vendor/autoload.php';

$servers = [];
$worker = static function (Closure $activity, bool $hasWork = true) use (&$servers): WorkItemLoop {
    $servers[] = $server = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($hasWork): void {
        if (str_ends_with($path, 'GetWorkItems')) {
            if (!$hasWork) {
                $server->respond($stream);

                return;
            }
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
    $signalLater(0.1);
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
    // One signal stops both, also the one without work, and their last act is to put back the handler of the app
    'two workers' => (static function () use ($worker, $signal): void {
        $ofTheApp = static function (): void {};
        pcntl_signal(SIGTERM, $ofTheApp);
        Concurrent::all($worker($signal)->run(...), $worker(static fn(): null => null, hasWork: false)->run(...));
        echo pcntl_signal_get_handler(SIGTERM) === $ofTheApp ? 'handler of the app is back' : 'handler is lost';
        pcntl_signal(SIGTERM, SIG_DFL);
    })(),
    // A worker that fails after a signal waits for the repeats, too
    'refused token' => (static function () use ($signal, $signalLater): void {
        $server = new GrpcServer(static function (GrpcServer $server, int $stream) use ($signal, $signalLater): void {
            $signal();
            $signalLater(0.15);
            $server->end($stream, 16, 'no token');
        });
        try {
            new WorkItemLoop(
                static fn(): Channel => new Channel($server->client),
                new LocalExecutor(new Registry(), new NullLogger()),
                1,
                new NullLogger(),
            )->run();
        } catch (GrpcException $failure) {
            echo $failure->status->name;
        }
    })(),
    'hanging' => $worker(static function () use ($signal, $hang): void {
        $signal();
        Concurrent::delay(0.55);
        $hang();
    })->run(),
    // As in a Symfony console application, which installs handlers for both signals
    'hanging with a previous handler' => (static function () use ($worker, $signal, $hang): void {
        pcntl_signal(SIGTERM, static function (): void {});
        $worker(static function () use ($signal, $hang): void {
            $signal();
            Concurrent::delay(0.55);
            $hang();
        })->run();
    })(),
    // The second worker starts while the first one drains, and gets a graceful stop of its own
    'overlapping' => $worker(static function () use ($signal, $worker): void {
        $signal();
        Concurrent::delay(0.55);
        $worker(static function () use ($signal): void {
            $signal();
        })->run();
    })->run(),
    // A worker that starts right after the signal belongs to the workers that it stops
    'overlapping at once' => $worker(static function () use ($signal, $worker): void {
        $signal();
        $worker(static function (): void {
            echo 'worked';
        })->run();
    })->run(),
    // Once the second worker has ended, the next signal must end the first one again
    'hanging after an overlap' => $worker(static function () use ($signal, $worker, $hang): void {
        $signal();
        Concurrent::delay(0.55);
        $second = null;
        $second = $worker(static function () use (&$second): void {
            $second?->stop();
        });
        $second->run();
        $hang();
    })->run(),
};
if (in_array($argv[1], ['repeated', 'refused token'], true)) {
    usleep(200_000); // a late repeat would now meet the default handler
}
echo $state();
$signal();
echo 'survived';
