<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Client\Transport\PollableTransport;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Task;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * How a blocking client method waits for the promise it built: a task of {@see Concurrent::all()} or
 * {@see Concurrent::race()} suspends when the
 * transport's calls are polled by the scheduler; anything else waits, which blocks.
 *
 * @internal used by the client handlers
 */
final class Await
{
    private function __construct() {}

    /**
     * @template T
     *
     * @param PromiseInterface<T, mixed> $promise
     *
     * @return T the fulfilled value; a rejection is thrown
     *
     * @throws TaskCancelled in a task whose group was cancelled
     */
    public static function on(PromiseInterface $promise, SidecarTransport $transport): mixed
    {
        $task = Scheduler::get()->suspendable();
        if ($task === null || !$transport instanceof PollableTransport || !$transport->isPolled()) {
            return $promise->wait();
        }

        return self::suspendTask($task, $promise);
    }

    /**
     * Waits for a promise that the scheduler polls itself, such as a gRPC message.
     *
     * @template T
     *
     * @param PromiseInterface<T, mixed> $promise
     *
     * @return T
     *
     * @throws TaskCancelled in a task whose group was cancelled
     */
    public static function polled(PromiseInterface $promise): mixed
    {
        $task = Scheduler::get()->suspendable();

        return $task === null ? $promise->wait() : self::suspendTask($task, $promise);
    }

    /**
     * @template T
     *
     * @param PromiseInterface<T, mixed> $promise
     *
     * @return T
     *
     * @throws TaskCancelled in a task whose group was cancelled
     */
    public static function suspendTask(Task $task, PromiseInterface $promise): mixed
    {
        $task->suspendOn($promise);
        \Fiber::suspend();

        return $promise->wait();
    }
}
