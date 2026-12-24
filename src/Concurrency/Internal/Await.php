<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Client\Internal\Transport\PollableTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tracing\Internal\TracedCall;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Bridges promise-based client methods to Fiber concurrency: tasks inside {@see Concurrent::all()} or
 * {@see Concurrent::race()} suspend when the transport is polled by the scheduler; all other callers block.
 *
 * @phpstan-import-type RequestOptions from SidecarTransport
 *
 * @internal used by client handlers
 */
final class Await
{
    private function __construct() {}

    /**
     * Sends a request, as a part of the current trace, and awaits its response.
     *
     * @param RequestOptions $options see {@see SidecarTransport::request()}
     *
     * @throws DaprException when the sidecar returns an error status or cannot be reached
     * @throws TaskCancelled in a task whose group was cancelled
     */
    public static function response(
        SidecarTransport $transport,
        string $method,
        string $path,
        array $options = [],
    ): ResponseInterface {
        return self::on(TracedCall::send($transport, $method, $path, $options), $transport);
    }

    /**
     * @template T
     *
     * @param PromiseInterface<T, mixed> $promise
     *
     * @return T the fulfilled value (rejections are thrown)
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
     * Awaits a promise polled directly by the scheduler, such as a gRPC message.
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
     * Waits for something that another task does. Outside of a task, returns at once, because a wait would also stop the
     * other one.
     *
     * @param \Closure(): bool $isDone
     *
     * @throws TaskCancelled in a task whose group was cancelled
     */
    public static function until(\Closure $isDone): void
    {
        while (!$isDone() && Scheduler::get()->suspendable() !== null) {
            Concurrent::delay(0.005);
        }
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
        try {
            $task->suspendOn($promise);
        } catch (TaskCancelled $cancelled) {
            $promise->cancel(); // or the call would go on with nobody waiting for it
            throw $cancelled;
        }
        \Fiber::suspend();

        return $promise->wait();
    }
}
