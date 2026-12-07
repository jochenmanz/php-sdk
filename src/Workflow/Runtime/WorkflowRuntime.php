<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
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
 * $runtime = new WorkflowRuntime(); // finds the sidecar through DAPR_GRPC_ENDPOINT or DAPR_GRPC_PORT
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
     * Omitted connection settings come from the environment, like every Dapr SDK: `DAPR_GRPC_ENDPOINT` (such as
     * `https://dapr.example.com:443`, where `https` turns on TLS), otherwise `localhost` on `DAPR_GRPC_PORT`
     * (default 50001) without TLS. The default worker sends `DAPR_API_TOKEN` on every call when it is set.
     *
     * @param ?TaskHubGrpcWorker $worker The worker that serves the sidecar. Pass one to customize how it connects
     *                                   (a subclass); `$daprHost`, `$daprPort`, `$useTls`, `$logger` and
     *                                   `DAPR_API_TOKEN` then configure nothing, because they only build the
     *                                   default worker. Give your worker the token through its `apiToken`.
     */
    public function __construct(
        ?string $daprHost = null,
        ?string $daprPort = null,
        ?bool $useTls = null,
        ?LoggerInterface $logger = null,
        ?TaskHubGrpcWorker $worker = null,
    ) {
        $this->registry = new Registry();
        if ($worker === null) {
            $sidecar = SidecarConfig::fromEnvironment();
            $worker = new TaskHubGrpcWorker(
                daprHost: $daprHost ?? $sidecar->grpcHost,
                daprPort: $daprPort ?? $sidecar->grpcPort,
                useTls: $useTls ?? $sidecar->grpcTls,
                logger: $logger ?? new NullLogger(),
                apiToken: $sidecar->apiToken,
            );
        }
        $this->worker = $worker;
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
     * Dapr sidecar via gRPC. It returns after `stop()`, or throws when the worker gives up reconnecting or the sidecar
     * rejects its credentials (a `GrpcException` with the sidecar's status, without retrying).
     *
     * A runtime serves once. The registry stays closed to new registrations once the worker has started, so a
     * second `start()` throws instead of serving a catalogue that may have changed. Create a new runtime to serve
     * again; it may reuse the same worker. A start that fails before the worker connected (such as missing gRPC
     * support) does not use the runtime up.
     *
     * @throws DaprException If ext-grpc, grpc/grpc or google/protobuf is missing
     * @throws IllegalStateTransition If the runtime is running or has already run
     */
    public function start(): void
    {
        if ($this->running) {
            throw new IllegalStateTransition('Runtime is already running.');
        }
        if ($this->registry->isFrozen()) {
            throw new IllegalStateTransition(
                'A runtime that has run cannot be restarted. Create a new WorkflowRuntime.',
            );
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
     * Create a workflow runtime; omitted options use the constructor defaults (the sidecar from the environment, no
     * logging).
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
            daprHost: $options['daprHost'] ?? null,
            daprPort: $options['daprPort'] ?? null,
            useTls: $options['useTls'] ?? null,
            logger: $options['logger'] ?? null,
        );
    }
}
