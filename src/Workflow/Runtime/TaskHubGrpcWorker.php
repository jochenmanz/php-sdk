<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Client\Grpc\Internal\CallMetadata;
use Dapr\Client\Grpc\Internal\RpcResponse;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\FailOrchestration;
use Dapr\Workflow\Runtime\History\ExecutionStarted;
use Dapr\Workflow\Runtime\History\HistoryEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * gRPC worker that communicates with Dapr sidecar using the TaskHubSidecarService protocol.
 *
 * This worker handles:
 * - Opening a server-streaming connection for GetWorkItems
 * - Receiving orchestrator and activity requests
 * - Executing registered workflows/activities
 * - Returning results to the sidecar via unary RPCs
 */
// @mago-expect lint:cyclomatic-complexity — worker maps the Dapr task protocol and completion actions
// @mago-expect lint:kan-defect — follows from the required workflow protocol branches
// @mago-expect lint:too-many-methods — one method per protocol operation and processing phase
class TaskHubGrpcWorker
{
    private const int RETRY_BASE_DELAY_MS = 1000;
    private const int RETRY_MAX_DELAY_MS = 30_000;
    private const int MAX_CONSECUTIVE_FAILURES = 5;
    private const int GRPC_PERMISSION_DENIED = 7;
    private const int GRPC_UNAUTHENTICATED = 16;

    private WorkerPhase $phase = WorkerPhase::Idle;

    protected mixed $channel = null;
    protected ?Proto\TaskHubSidecarServiceClient $client = null;
    protected LoggerInterface $logger;

    /**
     * @param ?string $apiToken Sent as `dapr-api-token` on every sidecar call when set. {@see WorkflowRuntime} passes
     *                          `DAPR_API_TOKEN`; a worker you construct yourself sends only the token you give it.
     */
    public function __construct(
        private readonly string $daprHost = 'localhost',
        private readonly string $daprPort = '50001',
        private readonly bool $useTls = false,
        ?LoggerInterface $logger = null,
        #[\SensitiveParameter]
        private readonly ?string $apiToken = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Start the worker loop. It returns after `stop()`, once the work item in progress is done, and the worker can
     * then serve again.
     *
     * A stop requested before this call cancels it: nothing connects and the registry stays open.
     *
     * A failed connection is retried with backoff, up to five quick failures in a row. A sidecar that rejects the
     * worker's credentials (gRPC UNAUTHENTICATED or PERMISSION_DENIED) ends the run at once with that status.
     *
     * @throws IllegalStateTransition When the worker is already serving
     * @throws GrpcException When the sidecar rejects the worker's credentials
     * @throws \Throwable The last connection failure once retries are exhausted
     */
    public function start(Registry $registry): void
    {
        if ($this->phase === WorkerPhase::StopPending) {
            $this->phase = WorkerPhase::Idle;
            $this->logger->info('Stop was requested before start; not connecting');

            return;
        }
        if ($this->phase !== WorkerPhase::Idle) {
            throw IllegalStateTransition::of($this, $this->phase, 'start');
        }

        // Running comes first, before anything user code can interrupt (the logger, a connection), so a stop that
        // arrives from then on is honored instead of being overwritten.
        $this->phase = WorkerPhase::Running;
        try {
            $this->logger->info('Starting workflow worker', [
                'host' => $this->daprHost,
                'port' => $this->daprPort,
            ]);

            if (!$this->isStopRequested()) {
                $this->initializeClient();
                $registry->freeze();
                $this->serve($registry);
            }
        } finally {
            $this->releaseClient();
            $this->phase = WorkerPhase::Idle;
        }

        $this->logger->info('Worker stopped');
    }

    private function serve(Registry $registry): void
    {
        $backoff = new ReconnectBackoff(self::MAX_CONSECUTIVE_FAILURES, $this->stableConnectionMs());

        while ($this->phase === WorkerPhase::Running) {
            $connectedAt = $this->monotonicMs();
            try {
                $this->hello();
                if ($this->isStopRequested()) {
                    return;
                }
                $this->getWorkItems($registry);
                $backoff->succeeded();
            } catch (\Throwable $e) {
                if ($this->isStopRequested()) {
                    return;
                }

                if (self::isCredentialRejection($e)) {
                    $this->logger->error('The sidecar rejected the worker; check DAPR_API_TOKEN', [
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                $failures = $backoff->failed($this->monotonicMs() - $connectedAt);
                $this->logger->error('Worker error', [
                    'error' => $e->getMessage(),
                    'retryCount' => $failures - 1,
                ]);

                if ($this->isStopRequested()) {
                    return;
                }

                if ($backoff->exhausted()) {
                    throw $e;
                }

                $delay = $this->retryDelayMs($failures);
                if (!$this->isStopRequested()) {
                    usleep(max(0, $delay) * 1000);
                }
            }
        }
    }

    /**
     * How long a connection must stay up before its failure counts as the first of a new streak. Twice the longest
     * retry delay, so a sidecar that keeps dropping the connection can never reset the streak by accident.
     */
    protected function stableConnectionMs(): int
    {
        return 2 * self::RETRY_MAX_DELAY_MS;
    }

    protected function monotonicMs(): int
    {
        return intdiv((int) hrtime(true), 1_000_000);
    }

    /**
     * Whether `stop()` was called and the current stream should be cancelled.
     */
    protected function isStopRequested(): bool
    {
        return $this->phase === WorkerPhase::Stopping || $this->phase === WorkerPhase::StopPending;
    }

    protected function retryDelayMs(int $retryCount): int
    {
        return min((self::RETRY_BASE_DELAY_MS * (2 ** $retryCount)) + random_int(0, 1000), self::RETRY_MAX_DELAY_MS);
    }

    /**
     * Fail with an actionable message before any Grpc or Protobuf class is autoloaded.
     *
     * grpc/grpc and google/protobuf are optional (suggested) dependencies, so
     * the Dapr\Workflow\Proto classes must not be touched until this passes.
     *
     * @throws \RuntimeException If the extension or a Composer package is missing
     */
    public static function assertGrpcAvailable(): void
    {
        $missing = [];

        if (!extension_loaded('grpc')) {
            $missing[] = 'ext-grpc (install with: pecl install grpc)';
        }

        if (!class_exists(\Grpc\BaseStub::class)) {
            $missing[] = 'grpc/grpc (install with: composer require grpc/grpc)';
        }

        // ext-protobuf is optional: google/protobuf ships a pure-PHP fallback
        if (!class_exists(\Google\Protobuf\Internal\Message::class)) {
            $missing[] = 'google/protobuf (install with: composer require google/protobuf)';
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                'The Dapr workflow runtime needs gRPC support that is not installed. Missing: '
                . implode('; ', $missing)
                . '.',
            );
        }
    }

    protected function initializeClient(): void
    {
        self::assertGrpcAvailable();

        $this->channel = $this->createChannel();
        $this->client = new Proto\TaskHubSidecarServiceClient(
            $this->daprHost . ':' . $this->daprPort,
            [
                'credentials' => $this->useTls
                    ? \Grpc\ChannelCredentials::createSsl()
                    : \Grpc\ChannelCredentials::createInsecure(),
            ],
            $this->channel,
        );
    }

    /**
     * Ask the worker to stop. Work is processed on the caller's stack, so this may run from inside a work item
     * (or a signal handler): it only changes the phase. The loop in `start()` ends after the current item and then
     * closes the channel, so the item in flight can still report its result. On an idle worker it cancels the next
     * `start()`.
     */
    public function stop(): void
    {
        $this->logger->info('Stopping worker...');
        match ($this->phase) {
            WorkerPhase::Running => $this->phase = WorkerPhase::Stopping,
            WorkerPhase::Stopping, WorkerPhase::StopPending => null,
            WorkerPhase::Idle => $this->phase = WorkerPhase::StopPending,
        };
    }

    protected function releaseClient(): void
    {
        if ($this->channel instanceof \Grpc\Channel) {
            $this->channel->close();
        }

        $this->channel = null;
        $this->client = null;
    }

    protected function createChannel(): \Grpc\Channel
    {
        $target = $this->daprHost . ':' . $this->daprPort;

        $opts = [
            'grpc.keepalive_time_ms' => 60_000,
            'grpc.keepalive_timeout_ms' => 20_000,
            'grpc.max_receive_message_length' => 128 * 1024 * 1024,
            'grpc.max_send_message_length' => 128 * 1024 * 1024,
            'grpc.primary_user_agent' => 'dapr-php-sdk/workflow',
        ];

        if ($this->useTls) {
            $opts['grpc.ssl_target_name_override'] = 'localhost';
        }
        $opts['credentials'] = $this->useTls
            ? \Grpc\ChannelCredentials::createSsl()
            : \Grpc\ChannelCredentials::createInsecure();

        return new \Grpc\Channel($target, $opts);
    }

    /**
     * The client that `initializeClient()` builds. Every sidecar call goes through it.
     */
    private function client(): Proto\TaskHubSidecarServiceClient
    {
        return $this->client ?? throw new \LogicException('The sidecar client is not initialized. Call start() first.');
    }

    /**
     * The metadata of every sidecar call, built like the native client's.
     *
     * @return array<string, list<string>>
     */
    private function callMetadata(): array
    {
        // A subclass may set the protected logger and client itself and skip this constructor, leaving no token.
        return CallMetadata::authenticated([], $this->apiToken ?? null);
    }

    /**
     * @throws GrpcException When the call ended with any status but OK, or with a status that has no integer code
     * @throws InvalidSidecarMessageException When the call returned no status record at all
     */
    private function assertOk(mixed $status, string $call): void
    {
        if (!$status instanceof \stdClass) {
            throw new InvalidSidecarMessageException("{$call} returned no gRPC status.");
        }

        RpcResponse::assertStatus($status);
    }

    /**
     * A rejected credential stays rejected however often the worker reconnects.
     */
    private static function isCredentialRejection(\Throwable $error): bool
    {
        if (!$error instanceof GrpcException) {
            return false;
        }

        return in_array($error->grpcStatus, [self::GRPC_UNAUTHENTICATED, self::GRPC_PERMISSION_DENIED], true);
    }

    protected function hello(): void
    {
        $this->logger->debug('Sending Hello to sidecar');
        if ($this->isStopRequested()) {
            return;
        }
        [, $status] = $this
            ->client()
            ->Hello(new \Google\Protobuf\GPBEmpty(), $this->callMetadata())
            ->wait();
        $this->assertOk($status, 'Hello');

        $this->logger->debug('Hello response received');
    }

    protected function getWorkItems(Registry $registry): void
    {
        $this->logger->debug('Opening GetWorkItems stream');
        if ($this->isStopRequested()) {
            return;
        }

        $request = new Proto\GetWorkItemsRequest();
        $request->setCapabilities([Proto\WorkerCapability::WORKER_CAPABILITY_HEALTH_PING]);

        $stream = $this->client()->GetWorkItems($request, $this->callMetadata());

        foreach ($this->workItems($stream) as $workItem) {
            if ($this->isStopRequested()) {
                $stream->cancel();
                return;
            }
            $this->processWorkItem($workItem, $registry);

            // A cancelled stream reports a non-OK status, which is the expected end of a requested stop.
            if ($this->isStopRequested()) {
                $stream->cancel();
                return;
            }
        }

        $this->assertOk($stream->getStatus(), 'GetWorkItems');
    }

    /**
     * The stream's messages, checked to be work items. `ServerStreamingCall` types them as mixed.
     *
     * @return \Generator<int, Proto\WorkItem>
     * @throws InvalidSidecarMessageException When the stream yields anything but a `WorkItem`
     */
    private function workItems(\Grpc\ServerStreamingCall $stream): \Generator
    {
        // @mago-expect analysis:mixed-assignment — Grpc\ServerStreamingCall::responses() is documented as mixed
        $responses = $stream->responses();
        if (!is_iterable($responses)) {
            throw new InvalidSidecarMessageException('The GetWorkItems stream is not iterable.');
        }

        // @mago-expect analysis:mixed-assignment — the stream's messages are untyped until checked below
        foreach ($responses as $response) {
            if (!$response instanceof Proto\WorkItem) {
                throw new InvalidSidecarMessageException(
                    'The GetWorkItems stream yielded ' . get_debug_type($response) . ' instead of a WorkItem.',
                );
            }

            yield $response;
        }
    }

    protected function processWorkItem(Proto\WorkItem $workItem, Registry $registry): void
    {
        if ($workItem->hasHealthPing()) {
            return;
        }

        $workflowRequest = $workItem->getWorkflowRequest();
        if ($workflowRequest !== null) {
            $this->executeOrchestrator($workflowRequest, $workItem->getCompletionToken(), $registry);
            return;
        }

        $activityRequest = $workItem->getActivityRequest();
        if ($activityRequest !== null) {
            $this->executeActivity($activityRequest, $workItem->getCompletionToken(), $registry);
            return;
        }

        $this->logger->debug('Ignoring unsupported work item', [
            'type' => $workItem->getRequest(),
        ]);
    }

    private function executeOrchestrator(
        Proto\WorkflowRequest $request,
        #[\SensitiveParameter]
        string $completionToken,
        Registry $registry,
    ): void {
        $instanceId = $request->getInstanceId();
        $executionId = $request->getExecutionIdUnwrapped() ?? '';

        $this->logger->info('Executing orchestrator', [
            'instanceId' => $instanceId,
            'executionId' => $executionId,
            'pastEventsCount' => count($request->getPastEvents()),
            'newEventsCount' => count($request->getNewEvents()),
        ]);

        // The outcome is decided here: a history that cannot be read or an output that cannot be serialized fails
        // the work item like any other execution error. Sending it is transport and stays outside the catch, so a
        // failed send reaches the reconnect loop instead of being answered with a second, contradicting completion.
        try {
            $response = $this->workflowResponse(
                $instanceId,
                $completionToken,
                $this->orchestrate($request, $instanceId, $executionId, $registry),
            );
        } catch (\Throwable $e) {
            $this->logger->error('Orchestrator execution failed', [
                'instanceId' => $instanceId,
                'error' => $e->getMessage(),
            ]);

            $response = $this->workflowResponse($instanceId, $completionToken, new OrchestrationResult(actions: [
                0 => new FailOrchestration(FailureDetails::fromThrowable($e)),
            ]));
        }

        $this->logger->debug('Completing orchestrator task', [
            'instanceId' => $instanceId,
            'actionCount' => count($response->getActions()),
        ]);
        $this->sendWorkflowResponse($response);
        $this->logger->debug('Orchestrator task completed', ['instanceId' => $instanceId]);
    }

    private function orchestrate(
        Proto\WorkflowRequest $request,
        string $instanceId,
        string $executionId,
        Registry $registry,
    ): OrchestrationResult {
        $pastEvents = $this->convertHistoryEvents($request->getPastEvents());
        $newEvents = $this->convertHistoryEvents($request->getNewEvents());
        $started = $this->executionStarted($pastEvents, $newEvents);
        $orchestratorName = $started->name ?? '';

        if (!$registry->hasOrchestrator($orchestratorName)) {
            throw new \RuntimeException("Orchestrator '{$orchestratorName}' is not registered.");
        }

        $orchestrator = $registry->getOrchestrator($orchestratorName);
        $executor = new OrchestrationExecutor($instanceId, $executionId);
        try {
            return $executor->execute($orchestrator, $started?->input, $pastEvents, $newEvents);
        } catch (ContinueAsNewException $e) {
            $this->logger->info('Workflow continuing as new instance', ['instanceId' => $instanceId]);

            // Continuing as new discards whatever the generation had scheduled, and its custom status.
            return new OrchestrationResult(actions: [0 => new ContinueAsNew($e->newInput)]);
        }
    }

    private function executeActivity(
        Proto\ActivityRequest $request,
        #[\SensitiveParameter]
        string $completionToken,
        Registry $registry,
    ): void {
        $name = $request->getName();
        $instanceId = $request->getWorkflowInstance()?->getInstanceId() ?? '';
        $taskId = $request->getTaskId();
        $input = JsonPayload::decode($request->getInputUnwrapped());

        $this->logger->info('Executing activity', [
            'name' => $name,
            'instanceId' => $instanceId,
            'taskId' => $taskId,
        ]);

        // As for orchestrators: the activity's outcome is decided in the try, and only its send is transport.
        try {
            $result = JsonPayload::encode($this->runActivity($request, $input, $registry));
            $response = $this->activityResponse($instanceId, $taskId, $completionToken)->setResult($result);
        } catch (\Throwable $e) {
            $this->logger->error('Activity execution failed', [
                'name' => $name,
                'instanceId' => $instanceId,
                'error' => $e->getMessage(),
            ]);

            $failure = FailureDetailsMapper::map(FailureDetails::fromThrowable($e));
            $response = $this->activityResponse($instanceId, $taskId, $completionToken)->setFailureDetails($failure);
        }

        $this->logger->debug('Completing activity task', [
            'instanceId' => $instanceId,
            'taskId' => $taskId,
            'hasError' => $response->getFailureDetails() !== null,
        ]);
        $this->sendActivityResponse($response);
        $this->logger->debug('Activity task completed', ['instanceId' => $instanceId, 'taskId' => $taskId]);
    }

    private function runActivity(Proto\ActivityRequest $request, mixed $input, Registry $registry): mixed
    {
        $name = $request->getName();
        if (!$registry->hasActivity($name)) {
            throw new \RuntimeException("Activity '{$name}' is not registered.");
        }

        $activity = $registry->getActivity($name);
        $context = new ActivityContext(
            activityName: $name,
            instanceId: $request->getWorkflowInstance()?->getInstanceId() ?? '',
            taskId: $request->getTaskId(),
            input: $input,
            taskExecutionId: $request->getTaskExecutionId(),
        );

        return $activity($context, $input);
    }

    private function workflowResponse(
        string $instanceId,
        #[\SensitiveParameter]
        string $completionToken,
        OrchestrationResult $result,
    ): Proto\WorkflowResponse {
        $response = new Proto\WorkflowResponse();
        $response->setInstanceId($instanceId);
        $response->setCompletionToken($completionToken);

        foreach ($result->actions as $taskId => $action) {
            $response->getActions()[] = WorkflowActionMapper::map($taskId, $action);
        }

        if ($result->customStatus !== null) {
            $response->setCustomStatus(JsonPayload::encode($result->customStatus));
        }

        return $response;
    }

    protected function sendWorkflowResponse(Proto\WorkflowResponse $response): void
    {
        [, $status] = $this->client()->CompleteWorkflowTask($response, $this->callMetadata())->wait();
        $this->assertOk($status, 'CompleteWorkflowTask');
    }

    private function activityResponse(
        string $instanceId,
        int $taskId,
        #[\SensitiveParameter]
        string $completionToken,
    ): Proto\ActivityResponse {
        $response = new Proto\ActivityResponse();
        $response->setInstanceId($instanceId);
        $response->setTaskId($taskId);
        $response->setCompletionToken($completionToken);

        return $response;
    }

    protected function sendActivityResponse(Proto\ActivityResponse $response): void
    {
        [, $status] = $this->client()->CompleteActivityTask($response, $this->callMetadata())->wait();
        $this->assertOk($status, 'CompleteActivityTask');
    }

    /**
     * @param iterable<Proto\HistoryEvent> $events
     * @return list<HistoryEvent>
     * @throws InvalidSidecarMessageException When the payload that an event's type names is missing
     */
    private function convertHistoryEvents(iterable $events): array
    {
        $result = [];
        foreach ($events as $event) {
            $result[] = HistoryEventMapper::map($event);
        }

        return $result;
    }

    /**
     * The first `executionStarted` event: it names the orchestrator and carries its input.
     *
     * @param list<HistoryEvent> $pastEvents
     * @param list<HistoryEvent> $newEvents
     */
    private function executionStarted(array $pastEvents, array $newEvents): ?ExecutionStarted
    {
        foreach ([...$pastEvents, ...$newEvents] as $event) {
            if ($event->data instanceof ExecutionStarted) {
                return $event->data;
            }
        }

        return null;
    }
}
