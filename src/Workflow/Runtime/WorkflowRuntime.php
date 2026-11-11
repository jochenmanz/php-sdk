<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Core workflow runtime for Dapr PHP SDK.
 *
 * This class provides a high-level API for registering and executing
 * workflow orchestrators and activities in a FrankenPHP worker environment.
 *
 * Usage:
 * ```php
 * $runtime = new WorkflowRuntime(
 *     daprHost: 'localhost',
 *     daprPort: '50001'
 * );
 *
 * // Register workflows
 * $runtime->registerWorkflow('OrderProcessing', function(WorkflowContext $ctx, $input) {
 *     $result = yield $ctx->callActivity('ProcessOrder', $input);
 *     yield $ctx->callActivity('SendConfirmation', $result);
 *     return $result;
 * });
 *
 * // Register activities
 * $runtime->registerActivity('ProcessOrder', function(ActivityContext $ctx, $input) {
 *     return ['status' => 'processed', 'orderId' => $input['orderId']];
 * });
 *
 * // Start the runtime (blocks, processes work items)
 * $runtime->start();
 * ```
 */
class WorkflowRuntime
{
    private readonly Registry $registry;
    private readonly TaskHubGrpcWorker $worker;
    private bool $running = false;

    /**
     * @param ?TaskHubGrpcWorker $worker The worker that serves the sidecar. Pass one to customize how it connects
     *                                   (a subclass); `$daprHost`, `$daprPort`, `$useTls` and `$logger` then
     *                                   configure nothing, because they only build the default worker.
     */
    public function __construct(
        string $daprHost = 'localhost',
        string $daprPort = '50001',
        bool $useTls = false,
        ?LoggerInterface $logger = null,
        ?TaskHubGrpcWorker $worker = null,
    ) {
        $this->registry = new Registry();
        $this->worker = $worker ?? new TaskHubGrpcWorker(
            daprHost: $daprHost,
            daprPort: $daprPort,
            useTls: $useTls,
            logger: $logger ?? new NullLogger(),
        );
    }

    /**
     * Register a workflow orchestrator.
     *
     * @param string          $name     Workflow name
     * @param callable        $workflow Workflow function: fn(WorkflowContext $ctx, mixed $input): mixed
     */
    public function registerWorkflow(string $name, callable $workflow): void
    {
        $this->registry->addNamedOrchestrator($name, $workflow);
    }

    /**
     * Register an activity.
     *
     * @param string   $name     Activity name
     * @param callable $activity Activity function: fn(ActivityContext $ctx, mixed $input): mixed
     */
    public function registerActivity(string $name, callable $activity): void
    {
        $this->registry->addNamedActivity($name, $activity);
    }

    /**
     * Start the runtime and begin processing work items.
     *
     * This method blocks and processes workflow/activity requests from the
     * Dapr sidecar via gRPC. It returns after `stop()`, or throws when the worker gives up reconnecting.
     *
     * A runtime serves once. The registry stays closed to new registrations once the worker has started, so a
     * second `start()` throws instead of serving a catalogue that may have changed. Create a new runtime to serve
     * again; it may reuse the same worker. A start that fails before the worker connected (such as missing gRPC
     * support) does not use the runtime up.
     *
     * @throws \RuntimeException If ext-grpc, grpc/grpc or google/protobuf is missing, or the runtime is
     *                           running or has already run
     */
    public function start(): void
    {
        if ($this->running) {
            throw new \RuntimeException('Runtime is already running.');
        }
        if ($this->registry->isRunning()) {
            throw new \RuntimeException('A runtime that has run cannot be restarted. Create a new WorkflowRuntime.');
        }

        $this->running = true;
        try {
            $this->worker->start($this->registry);
        } finally {
            $this->running = false;
        }
    }

    /**
     * Ask the running worker to stop. It finishes the work item in progress, so `start()` returns, and
     * `isRunning()` turns false, only afterwards. Does nothing when the runtime is not running.
     */
    public function stop(): void
    {
        if ($this->running) {
            $this->worker->stop();
        }
    }

    /**
     * Whether `start()` is serving work items: true from the call until it returns or throws.
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Get the registry for manual registration.
     */
    public function getRegistry(): Registry
    {
        return $this->registry;
    }

    /**
     * Create a workflow runtime; omitted options use the constructor defaults
     * (localhost, 50001, no TLS, no logging).
     *
     * @param array{
     *     daprHost?: string,
     *     daprPort?: string,
     *     useTls?: bool,
     *     logger?: LoggerInterface|null
     * } $options Configuration options
     */
    public static function create(array $options = []): self
    {
        return new self(
            daprHost: $options['daprHost'] ?? 'localhost',
            daprPort: $options['daprPort'] ?? '50001',
            useTls: $options['useTls'] ?? false,
            logger: $options['logger'] ?? null,
        );
    }
}
