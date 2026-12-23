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

$worker(static function () use ($argv, $signal): void {
    $signal();
    $signal();
    if ($argv[1] === 'again') {
        return;
    }
    // Outlast the window, then hang where no PHP code runs
    Concurrent::delay(0.7);
    exec('(sleep 0.2; kill -TERM ' . posix_getpid() . ') >/dev/null 2>&1 &');
    $quiet = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    fread($quiet[0], 1);
})->run();
echo $state();

// Overlapping workers: the second one starts while the first one drains, and gets a graceful stop of its own
$second = null;
$first = $worker(static function () use ($signal, $worker, &$second): void {
    $signal();
    Concurrent::delay(0.7);
    $second = $worker(static function () use ($signal): void {
        Concurrent::delay(0.7);
        $signal();
    });
    $second->run();
});
$first->run();
echo $state();
$signal();
echo 'survived';
