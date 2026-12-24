<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Worker\Internal\MessageQueue;
use Dapr\Worker\Internal\StreamSession;
use Dapr\Worker\Internal\StreamWorker;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkScope;
use Psr\Log\LoggerInterface;

/**
 * Receives work items from the sidecar, dispatches them to an executor, and reports results over one gRPC connection.
 * Unreported work items are redelivered by the sidecar, so activities are at-least-once.
 *
 * @internal
 */
final class WorkItemLoop implements StreamSession
{
    private const string HELLO = '/TaskHubSidecarService/Hello';
    private const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** Enable health pings so intermediaries do not drop an idle work-item stream. */
    private const int HEALTH_PING = 3;

    /** The sidecar may send only the events since the last turn of an instance. */
    private const int STATEFUL_HISTORY = 2;

    private const float HELLO_TIMEOUT = 10.0;

    private readonly StreamWorker $worker;

    private ?MessageQueue $queue = null;

    /**
     * @param Closure(): Channel $connect
     * @param positive-int $concurrency max concurrent work items
     * @param int $firstDelayMs initial reconnect backoff in ms (doubles on each failure)
     */
    // @mago-expect lint:excessive-parameter-list — the last two are optional and named
    public function __construct(
        Closure $connect,
        private readonly WorkItemExecutor $executor,
        private readonly int $concurrency,
        private readonly LoggerInterface $logger,
        int $firstDelayMs = 1_000,
        private readonly WorkScope $scope = new WorkScope(),
    ) {
        $this->worker = new StreamWorker('workflow', $connect, $this, $logger, $firstDelayMs);
    }

    /**
     * Runs until {@see stop()} is called.
     *
     * @throws IllegalStateTransition if already running
     * @throws DaprException the last failure when credentials are rejected or the sidecar stays unreachable
     */
    public function run(): void
    {
        $this->worker->run();
    }

    /**
     * Requests a graceful drain after in-flight work completes.
     */
    public function stop(): void
    {
        $this->worker->stop();
    }

    public function limit(WorkerLimits $limits): void
    {
        $this->worker->limits = $limits;
    }

    #[\Override]
    public function release(): void
    {
        $this->queue?->release();
    }

    #[\Override]
    public function isPermanent(DaprException $failure): bool
    {
        return $failure instanceof DispatchFailure && $failure->permanent;
    }

    /**
     * Ends when either the connection or work-item stream closes: the sidecar stops accepting results for that
     * session, so in-flight work is cancelled and redelivered by the sidecar.
     */
    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        // GetWorkItems stays open while completions use the same connection.
        $channel->requireConcurrentStreams(2);
        $channel->unary(self::HELLO, [], self::HELLO_TIMEOUT);
        $remembers = $this->executor instanceof RemembersHistory;
        $executor = $remembers ? $this->executor->connectedTo($channel) : $this->executor;
        $stream = $channel->serverStream(self::GET_WORK_ITEMS, [
            'capabilities' => $remembers ? [self::HEALTH_PING, self::STATEFUL_HISTORY] : [self::HEALTH_PING],
        ]);
        $queue = new MessageQueue($channel, $stream);
        $this->queue = $queue;
        $this->logger->info('The workflow worker is connected');
        try {
            Concurrent::race($queue->awaitEnd(...), function () use ($channel, $queue, $executor, $isRunning): void {
                $slot = fn() => $this->work($channel, $queue, $executor, $isRunning);
                Concurrent::all(...array_fill(0, $this->concurrency, $slot));
                if (!$queue->isOpen()) {
                    $queue->awaitEnd();
                }
            });
        } finally {
            $this->queue = null;
        }
    }

    /**
     * Isolates per-item execution failures so only transport errors terminate the session.
     *
     * @param Closure(): bool $isRunning
     *
     * @throws DaprException on connection failure
     */
    private function work(Channel $channel, MessageQueue $queue, WorkItemExecutor $executor, Closure $isRunning): void
    {
        $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
        while (($item = $queue->next($isWanted)) !== null) {
            try {
                $result = $this->scope->run(static fn(): ?WorkItemResult => $executor->execute($item, $isWanted));
            } catch (DaprException $failure) {
                if ($failure instanceof DispatchFailure) {
                    throw $failure;
                }
                if ($isWanted()) {
                    $this->logger->error('A workflow item could not be executed: {message}', [
                        'message' => $failure->getMessage(),
                        'exception' => $failure,
                    ]);
                }
                continue;
            }
            if ($result !== null && $queue->isOpen()) {
                $this->report($channel, $result);
            }
        }
    }

    /**
     * @throws DaprException when delivery of the result is uncertain (the sidecar will redeliver in a new session)
     */
    private function report(Channel $channel, WorkItemResult $result): void
    {
        try {
            $channel->send($result->kind->rpc(), $result->message);
        } catch (GrpcException $refused) {
            $failed = $result->refused($refused);
            $this->logger->error('The sidecar refused the result of a workflow item: {message}', [
                'message' => $refused->getMessage(),
                'exception' => $refused,
            ]);
            // Report a failure so the workflow does not hang forever retrying an oversized result.
            if ($failed !== null) {
                $channel->send($failed->kind->rpc(), $failed->message);
            }
        }
    }
}
