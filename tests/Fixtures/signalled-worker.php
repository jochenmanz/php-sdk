<?php

declare(strict_types=1);

/*
 * Runs signalled workers in a process of their own, since the outcome is how the process ends.
 */

use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Workflow\Runtime\StopSignals;
use Dapr\Workflow\Runtime\LocalExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkItemLoop;
use Psr\Log\NullLogger;

require __DIR__ . '/../../vendor/autoload.php';

$loop = new WorkItemLoop(
    static fn(): never => throw new SidecarUnavailable('no sidecar'),
    new LocalExecutor(new Registry(), new NullLogger()),
    1,
    new NullLogger(),
);
$signal = static fn(): bool => posix_kill(posix_getpid(), SIGTERM);

StopSignals::watch($loop);
$signal();
$signal();
if ($argv[1] === 'hanging') {
    // The next signal must terminate the process even when no PHP code is executing.
    usleep(1_100_000);
    StopSignals::release();
    exec('(sleep 0.2; kill -TERM ' . posix_getpid() . ') >/dev/null 2>&1 &');
    [$quiet] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    fread($quiet, 1);
}
StopSignals::unwatch($loop);
$signal();
echo 'stopped,';

StopSignals::watch($loop);
StopSignals::unwatch($loop);
$signal();
echo 'survived';
