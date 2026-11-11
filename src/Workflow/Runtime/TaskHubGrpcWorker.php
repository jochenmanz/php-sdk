<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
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
    private const int MAX_CONCURRENT_WORK_ITEMS = 10;
    private const int MAX_QUEUE_SIZE = 100;
    private const int RETRY_BASE_DELAY_MS = 1000;
    private const int RETRY_MAX_DELAY_MS = 30_000;

    private bool $stopWorker = false;
    private int $concurrentWorkItems = 0;
    /** @var array<Proto\WorkItem> */
    private array $workQueue = [];

    protected mixed $channel = null;
    protected ?Proto\TaskHubSidecarServiceClient $client = null;
    protected LoggerInterface $logger;

    public function __construct(
        private readonly string $daprHost = 'localhost',
        private readonly string $daprPort = '50001',
        private readonly bool $useTls = false,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Start the worker loop.
     */
    public function start(Registry $registry): void
    {
        $this->logger->info('Starting workflow worker', [
            'host' => $this->daprHost,
            'port' => $this->daprPort,
        ]);

        $this->initializeClient();
        $registry->markRunning();

        $retryCount = 0;

        while (!$this->stopWorker) {
            try {
                $this->hello();
                $this->getWorkItems($registry);
                $retryCount = 0;
            } catch (\Throwable $e) {
                $this->logger->error('Worker error', [
                    'error' => $e->getMessage(),
                    'retryCount' => $retryCount,
                ]);

                $retryCount++;

                if ($retryCount >= 5) {
                    throw $e;
                }

                usleep(max(0, $this->retryDelayMs($retryCount)) * 1000);
            }
        }

        $this->logger->info('Worker stopped');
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
     * Stop the worker gracefully.
     */
    public function stop(): void
    {
        $this->logger->info('Stopping worker...');
        $this->stopWorker = true;

        $timeout = 30;
        $start = time();

        while ($this->concurrentWorkItems > 0 && (time() - $start) < $timeout) {
            usleep(100_000);
        }

        if ($this->channel instanceof \Grpc\Channel) {
            $this->channel->close();
            $this->channel = null;
        }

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

    private function assertOk(mixed $status, string $call): void
    {
        if (($status->code ?? \Grpc\STATUS_OK) !== \Grpc\STATUS_OK) {
            throw new \RuntimeException("{$call} failed: [{$status->code}] {$status->details}");
        }
    }

    protected function hello(): void
    {
        $this->logger->debug('Sending Hello to sidecar');

        $call = $this->client->Hello(new \Google\Protobuf\GPBEmpty());
        [, $status] = $call->wait();
        $this->assertOk($status, 'Hello');

        $this->logger->debug('Hello response received');
    }

    protected function getWorkItems(Registry $registry): void
    {
        $this->logger->debug('Opening GetWorkItems stream');

        $request = new Proto\GetWorkItemsRequest();
        $request->setCapabilities([Proto\WorkerCapability::WORKER_CAPABILITY_HEALTH_PING]);

        $stream = $this->client->GetWorkItems($request);

        foreach ($stream->responses() as $response) {
            if ($this->stopWorker) {
                $stream->cancel();
                break;
            }
            /** @var Proto\WorkItem $response */
            $this->processWorkItem($response, $registry);
        }

        $this->assertOk($stream->getStatus(), 'GetWorkItems');
    }

    protected function processWorkItem(Proto\WorkItem $workItem, Registry $registry): void
    {
        if ($workItem->hasHealthPing()) {
            return;
        }

        if ($this->concurrentWorkItems >= self::MAX_CONCURRENT_WORK_ITEMS) {
            if (count($this->workQueue) >= self::MAX_QUEUE_SIZE) {
                $this->logger->warning('Work queue is full, dropping work item');
                return;
            }

            $this->workQueue[] = $workItem;
            return;
        }

        $this->concurrentWorkItems++;

        try {
            if ($workItem->hasWorkflowRequest()) {
                $this->executeOrchestrator($workItem, $registry);
                return;
            }

            if ($workItem->hasActivityRequest()) {
                $this->executeActivity($workItem, $registry);
                return;
            }

            $this->logger->debug('Ignoring unsupported work item', [
                'type' => $workItem->getRequest(),
            ]);
        } finally {
            $this->concurrentWorkItems--;
            $this->drainQueue($registry);
        }
    }

    private function drainQueue(Registry $registry): void
    {
        while ($this->concurrentWorkItems < self::MAX_CONCURRENT_WORK_ITEMS && $this->workQueue !== []) {
            $workItem = array_shift($this->workQueue);
            $this->processWorkItem($workItem, $registry);
        }
    }

    private function executeOrchestrator(Proto\WorkItem $workItem, Registry $registry): void
    {
        $orchestratorRequest = $workItem->getWorkflowRequest();
        $instanceId = $orchestratorRequest->getInstanceId();
        $executionId = $orchestratorRequest->getExecutionIdUnwrapped() ?? '';
        $completionToken = $workItem->getCompletionToken();
        $pastEvents = $this->convertHistoryEvents($orchestratorRequest->getPastEvents());
        $newEvents = $this->convertHistoryEvents($orchestratorRequest->getNewEvents());

        $this->logger->info('Executing orchestrator', [
            'instanceId' => $instanceId,
            'executionId' => $executionId,
            'pastEventsCount' => count($pastEvents),
            'newEventsCount' => count($newEvents),
        ]);

        try {
            $orchestratorName = $this->extractOrchestratorName($pastEvents, $newEvents);

            if (!$registry->hasOrchestrator($orchestratorName)) {
                throw new \RuntimeException("Orchestrator '{$orchestratorName}' is not registered.");
            }

            $orchestrator = $registry->getOrchestrator($orchestratorName);
            $executor = new OrchestrationExecutor($instanceId, $executionId);
            $input = $this->extractInput($pastEvents, $newEvents);
            try {
                $result = $executor->execute($orchestrator, $input, $pastEvents, $newEvents);
            } catch (ContinueAsNewException $e) {
                $this->handleContinueAsNew($instanceId, $completionToken, $e);
                return;
            }

            $this->completeOrchestratorTask($instanceId, $completionToken, $result);
        } catch (\Throwable $e) {
            $this->logger->error('Orchestrator execution failed', [
                'instanceId' => $instanceId,
                'error' => $e->getMessage(),
            ]);

            $this->completeOrchestratorTask($instanceId, $completionToken, null, $e);
        }
    }

    private function executeActivity(Proto\WorkItem $workItem, Registry $registry): void
    {
        $activityRequest = $workItem->getActivityRequest();
        $name = $activityRequest->getName();
        $instanceId = $activityRequest->getWorkflowInstance()?->getInstanceId() ?? '';
        $taskId = $activityRequest->getTaskId();
        $completionToken = $workItem->getCompletionToken();
        $input = $this->decodeJsonValue($activityRequest->getInputUnwrapped());

        $this->logger->info('Executing activity', [
            'name' => $name,
            'instanceId' => $instanceId,
            'taskId' => $taskId,
        ]);

        try {
            if (!$registry->hasActivity($name)) {
                throw new \RuntimeException("Activity '{$name}' is not registered.");
            }

            $activity = $registry->getActivity($name);

            $context = new ActivityContext(
                activityName: $name,
                instanceId: $instanceId,
                taskId: $taskId,
                input: $input,
                taskExecutionId: $activityRequest?->getTaskExecutionId() ?? '',
            );

            $result = $activity($context, $input);

            $this->completeActivityTask($instanceId, $taskId, $completionToken, $result);
        } catch (\Throwable $e) {
            $this->logger->error('Activity execution failed', [
                'name' => $name,
                'instanceId' => $instanceId,
                'error' => $e->getMessage(),
            ]);

            $this->completeActivityTask($instanceId, $taskId, $completionToken, null, $e);
        }
    }

    private function completeOrchestratorTask(
        string $instanceId,
        #[\SensitiveParameter]
        string $completionToken,
        ?OrchestrationResult $result,
        ?\Throwable $error = null,
    ): void {
        $this->logger->debug('Completing orchestrator task', [
            'instanceId' => $instanceId,
            'hasResult' => $result !== null,
            'hasError' => $error !== null,
        ]);

        $response = new Proto\WorkflowResponse();
        $response->setInstanceId($instanceId);
        $response->setCompletionToken($completionToken);

        if ($result !== null) {
            foreach ($result->actions as $taskId => $action) {
                $protoAction = new Proto\WorkflowAction();
                $protoAction->setId($taskId);

                match ($action['type']) {
                    'scheduleTask' => $protoAction->setScheduleTask(
                        new Proto\ScheduleTaskAction()
                            ->setName($action['name'])
                            ->setInput($this->encodeJsonValue($action['input']))
                            ->setTaskExecutionId((string) $action['taskExecutionId']),
                    ),
                    'createChildWorkflow' => $protoAction->setCreateChildWorkflow(
                        new Proto\CreateChildWorkflowAction()
                            ->setInstanceId($action['instanceId'])
                            ->setName($action['name'])
                            ->setInput($this->encodeJsonValue($action['input']))
                            ->setVersion(
                                $action['version'] !== null
                                    ? new \Google\Protobuf\StringValue()->setValue($action['version'])
                                    : null,
                            )
                            ->setRetryParentInstanceInfo($this->retryParentInstanceInfo($action)),
                    ),
                    'createTimer' => $protoAction->setCreateTimer(
                        new Proto\CreateTimerAction()
                            ->setFireAt($this->timestamp($action['fireAt']))
                            ->setCreateTimer(new Proto\TimerOriginCreateTimer()),
                    ),
                    'createEventTimeout' => $protoAction->setCreateTimer(
                        new Proto\CreateTimerAction()
                            ->setFireAt($this->timestamp($action['fireAt']))
                            ->setExternalEvent(new Proto\TimerOriginExternalEvent()->setName($action['eventName'])),
                    ),
                    'createRetryTimer' => $protoAction->setCreateTimer($this->retryTimer($action)),
                    'completeOrchestration' => $protoAction->setCompleteWorkflow(
                        new Proto\CompleteWorkflowAction()
                            ->setWorkflowStatus(self::workflowStatus($action['status'] ?? 'completed'))
                            ->setResult($this->encodeJsonValue($action['result'])),
                    ),
                    default => $this->logger->warning("Unknown action type: {$action['type']}"),
                };

                $response->getActions()[] = $protoAction;
            }

            if ($result->customStatus !== null) {
                $response->setCustomStatus($this->encodeJsonValue($result->customStatus));
            }
        }

        if ($error !== null) {
            $protoAction = new Proto\WorkflowAction();
            $protoAction->setId(0);
            $protoAction->setCompleteWorkflow(
                new Proto\CompleteWorkflowAction()
                    ->setWorkflowStatus(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED)
                    ->setFailureDetails($this->failureDetails($error)),
            );
            $response->getActions()[] = $protoAction;
        }

        $this->sendWorkflowResponse($response);

        $this->logger->debug('Orchestrator task completed', ['instanceId' => $instanceId]);
    }

    protected function sendWorkflowResponse(Proto\WorkflowResponse $response): void
    {
        [, $status] = $this->client->CompleteWorkflowTask($response)->wait();
        $this->assertOk($status, 'CompleteWorkflowTask');
    }

    /**
     * Retry attempts 2 and later of a child workflow link back to the first attempt's instance.
     * The action of the first attempt, or of a call without a policy, has no such key.
     */
    private function retryParentInstanceInfo(array $createChildWorkflow): ?Proto\RetryParentInstanceInfo
    {
        if (!array_key_exists('retryParentInstanceId', $createChildWorkflow)) {
            return null;
        }

        return new Proto\RetryParentInstanceInfo()->setInstanceID(
            (string) $createChildWorkflow['retryParentInstanceId'],
        );
    }

    /**
     * The timer of a retry chain: `activityRetry` carries the task execution ID, `childWorkflowRetry`
     * the first attempt's instance ID.
     */
    private function retryTimer(array $createRetryTimer): Proto\CreateTimerAction
    {
        $timer = new Proto\CreateTimerAction()
            ->setFireAt($this->timestamp((string) $createRetryTimer['fireAt']))
            ->setName((string) $createRetryTimer['name']);

        return match ($createRetryTimer['origin']) {
            'activityRetry' => $timer->setActivityRetry(new Proto\TimerOriginActivityRetry()->setTaskExecutionId(
                (string) $createRetryTimer['taskExecutionId'],
            )),
            'childWorkflowRetry'
                => $timer->setChildWorkflowRetry(new Proto\TimerOriginChildWorkflowRetry()->setInstanceId(
                (string) $createRetryTimer['instanceId'],
            )),
            default => throw new \InvalidArgumentException(
                "Unknown retry timer origin '{$createRetryTimer['origin']}'",
            ),
        };
    }

    private function timestamp(string $time): \Google\Protobuf\Timestamp
    {
        $timestamp = new \Google\Protobuf\Timestamp();
        $timestamp->fromDateTime(new \DateTime($time));
        return $timestamp;
    }

    private static function workflowStatus(string $status): int
    {
        return match ($status) {
            'completed' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
            'failed' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED,
            'terminated' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_TERMINATED,
            'continued_as_new' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
            default => throw new \InvalidArgumentException("Unknown workflow status '{$status}'"),
        };
    }

    private function failureDetails(\Throwable $error): Proto\TaskFailureDetails
    {
        return new Proto\TaskFailureDetails()
            ->setErrorType($error::class)
            ->setErrorMessage($error->getMessage())
            ->setIsNonRetriable($error instanceof NonRetriableException)
            ->setStackTrace(new \Google\Protobuf\StringValue()->setValue($error->getTraceAsString()));
    }

    private function handleContinueAsNew(
        string $instanceId,
        #[\SensitiveParameter]
        string $completionToken,
        ContinueAsNewException $e,
    ): void {
        $this->logger->info('Workflow continuing as new instance', [
            'instanceId' => $instanceId,
        ]);

        $response = new Proto\WorkflowResponse();
        $response->setInstanceId($instanceId);
        $response->setCompletionToken($completionToken);

        $protoAction = new Proto\WorkflowAction();
        $protoAction->setId(0);
        $protoAction->setCompleteWorkflow(
            new Proto\CompleteWorkflowAction()
                ->setWorkflowStatus(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW)
                ->setResult($this->encodeJsonValue($e->newInput)),
        );
        $response->getActions()[] = $protoAction;

        $this->sendWorkflowResponse($response);

        $this->logger->debug('ContinueAsNew completed', ['instanceId' => $instanceId]);
    }

    private function completeActivityTask(
        string $instanceId,
        int $taskId,
        #[\SensitiveParameter]
        string $completionToken,
        mixed $result,
        ?\Throwable $error = null,
    ): void {
        $this->logger->debug('Completing activity task', [
            'instanceId' => $instanceId,
            'taskId' => $taskId,
            'hasResult' => $result !== null,
            'hasError' => $error !== null,
        ]);

        $response = new Proto\ActivityResponse();
        $response->setInstanceId($instanceId);
        $response->setTaskId($taskId);
        $response->setCompletionToken($completionToken);

        if ($error !== null) {
            $response->setFailureDetails($this->failureDetails($error));
        }

        if ($error === null) {
            $response->setResult($this->encodeJsonValue($result));
        }

        $this->sendActivityResponse($response);

        $this->logger->debug('Activity task completed', [
            'instanceId' => $instanceId,
            'taskId' => $taskId,
        ]);
    }

    protected function sendActivityResponse(Proto\ActivityResponse $response): void
    {
        [, $status] = $this->client->CompleteActivityTask($response)->wait();
        $this->assertOk($status, 'CompleteActivityTask');
    }

    /**
     * @param iterable<Proto\HistoryEvent> $events
     * @return list<array{type: string, name?: string, input?: mixed, ...}>
     */
    private function convertHistoryEvents(iterable $events): array
    {
        $result = [];
        foreach ($events as $event) {
            $result[] = $this->convertHistoryEvent($event);
        }
        return $result;
    }

    /**
     * Map a proto history event to the executor's array format. Sequence-bearing
     * events expose `taskId`: the eventId for scheduled/created events, and the
     * referenced scheduled ID for completions.
     */
    protected function convertHistoryEvent(Proto\HistoryEvent $event): array
    {
        $type = $event->getEventType();
        // DateTimeImmutable preserves protobuf timestamps at microsecond precision.
        $data = [
            'type' => $type,
            'eventId' => $event->getEventId(),
            'timestamp' => $event->hasTimestamp()
                ? \DateTimeImmutable::createFromInterface($event->getTimestamp()->toDateTime())
                : null,
        ];

        return match ($type) {
            'executionStarted' => [
                ...$data,
                'name' => $event->getExecutionStarted()->getName(),
                'input' => $this->decodeJsonValue($event->getExecutionStarted()->getInputUnwrapped()),
                'scheduledTime' => $event->getExecutionStarted()->hasScheduledStartTimestamp()
                    ? \DateTimeImmutable::createFromInterface(
                        $event->getExecutionStarted()->getScheduledStartTimestamp()->toDateTime(),
                    )
                    : null,
            ],
            'executionTerminated' => [
                ...$data,
                'output' => $this->decodeJsonValue($event->getExecutionTerminated()->getInputUnwrapped()),
            ],
            'taskScheduled' => [
                ...$data,
                'taskId' => $event->getEventId(),
                'name' => $event->getTaskScheduled()->getName(),
                'taskExecutionId' => $event->getTaskScheduled()?->getTaskExecutionId() ?? '',
            ],
            'taskCompleted' => [
                ...$data,
                'taskId' => $event->getTaskCompleted()->getTaskScheduledId(),
                'result' => $this->decodeJsonValue($event->getTaskCompleted()->getResultUnwrapped()),
            ],
            'taskFailed' => [
                ...$data,
                'taskId' => $event->getTaskFailed()->getTaskScheduledId(),
                'failureDetails' => $this->convertFailureDetails($event->getTaskFailed()->getFailureDetails()),
            ],
            'childWorkflowInstanceCreated' => [
                ...$data,
                'taskId' => $event->getEventId(),
                'instanceId' => $event->getChildWorkflowInstanceCreated()->getInstanceId(),
                'name' => $event->getChildWorkflowInstanceCreated()?->getName(),
            ],
            'childWorkflowInstanceCompleted' => [
                ...$data,
                'taskId' => $event->getChildWorkflowInstanceCompleted()->getTaskScheduledId(),
                'result' => $this->decodeJsonValue($event->getChildWorkflowInstanceCompleted()->getResultUnwrapped()),
            ],
            'childWorkflowInstanceFailed' => [
                ...$data,
                'taskId' => $event->getChildWorkflowInstanceFailed()->getTaskScheduledId(),
                'failureDetails' => $this->convertFailureDetails(
                    $event->getChildWorkflowInstanceFailed()->getFailureDetails(),
                ),
            ],
            'timerCreated' => [...$data, 'taskId' => $event->getEventId()],
            'timerFired' => [...$data, 'taskId' => $event->getTimerFired()->getTimerId()],
            'eventRaised' => [
                ...$data,
                'eventName' => $event->getEventRaised()->getName(),
                'data' => $this->decodeJsonValue($event->getEventRaised()->getInputUnwrapped()),
            ],
            default => $data,
        };
    }

    private function convertFailureDetails(?Proto\TaskFailureDetails $details): array
    {
        return [
            'errorType' => $details?->getErrorType() ?? 'ActivityFailed',
            'errorMessage' => $details?->getErrorMessage() ?? 'Activity failed',
            'stackTrace' => $details?->getStackTraceUnwrapped(),
            'isNonRetriable' => $details?->getIsNonRetriable() ?? false,
            'innerFailure' => $details?->hasInnerFailure() === true
                ? $this->convertFailureDetails($details->getInnerFailure())
                : null,
        ];
    }

    private function decodeJsonValue(?string $json): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $json;
    }

    private function encodeJsonValue(mixed $value): ?\Google\Protobuf\StringValue
    {
        if ($value === null) {
            return null;
        }
        $json = json_encode($value);
        if ($json === false) {
            return null;
        }
        $wrapper = new \Google\Protobuf\StringValue();
        $wrapper->setValue($json);
        return $wrapper;
    }

    /**
     * @param list<array{type: string, name?: string, ...}> $pastEvents
     * @param list<array{type: string, name?: string, ...}> $newEvents
     */
    private function extractOrchestratorName(array $pastEvents, array $newEvents): string
    {
        foreach (array_merge($pastEvents, $newEvents) as $event) {
            if ($event['type'] === 'executionStarted') {
                return $event['name'] ?? '';
            }
        }
        return '';
    }

    /**
     * @param list<array{type: string, input?: mixed, ...}> $pastEvents
     * @param list<array{type: string, input?: mixed, ...}> $newEvents
     */
    private function extractInput(array $pastEvents, array $newEvents): mixed
    {
        foreach (array_merge($pastEvents, $newEvents) as $event) {
            if ($event['type'] === 'executionStarted') {
                return $event['input'] ?? null;
            }
        }
        return null;
    }
}
