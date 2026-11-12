<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * What a `TaskHubGrpcWorker` is doing: not serving, serving, or finishing the work item in progress after a stop was
 * requested. A run that ends returns the worker to `Idle`, so it can serve again.
 *
 * `StopPending` is an idle worker that was asked to stop, such as by a signal before `start()`: that one `start()`
 * returns without connecting, and the worker is `Idle` again.
 *
 * @internal
 */
enum WorkerPhase
{
    case Idle;
    case StopPending;
    case Running;
    case Stopping;
}
