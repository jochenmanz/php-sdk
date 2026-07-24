<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Runtime\ContinueAsNewException;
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
class TaskHubGrpcWorker
{
    private const int MAX_CONCURRENT_WORK_ITEMS = 10;
    private const int MAX_QUEUE_SIZE = 100;
    private const int RETRY_BASE_DELAY_MS = 1000;
    private const int RETRY_MAX_DELAY_MS = 30000;

    private bool $stopWorker = false;
    private int $concurrentWorkItems = 0;
    /** @var array<WorkItem> */
    private array $workQueue = [];

    protected mixed $channel = null;
    protected ?TaskHubSidecarServiceClient $client = null;
    protected ?LoggerInterface $logger = null;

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

                $delay = min(
                    (self::RETRY_BASE_DELAY_MS * (2 ** $retryCount)) + random_int(0, 1000),
                    self::RETRY_MAX_DELAY_MS,
                );

                usleep($delay * 1000);
            }
        }

        $this->logger->info('Worker stopped');
    }

    protected function initializeClient(): void
    {
        if (!extension_loaded('grpc')) {
            throw new \RuntimeException(
                'ext-grpc is required for the workflow gRPC worker. '
                . 'Install with: pecl install grpc'
            );
        }
        if (!extension_loaded('protobuf')) {
            throw new \RuntimeException(
                'ext-protobuf is required for the workflow gRPC worker. '
                . 'Install with: pecl install protobuf'
            );
        }

        $this->channel = $this->createChannel();
        $this->client = new TaskHubSidecarServiceClient($this->daprHost . ':' . $this->daprPort, [
            'grpc.keepalive_time_ms' => 60000,
            'grpc.keepalive_timeout_ms' => 20000,
            'grpc.max_receive_message_length' => 128 * 1024 * 1024,
            'grpc.max_send_message_length' => 128 * 1024 * 1024,
        ]);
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
            usleep(100000);
        }

        if ($this->channel !== null) {
            $this->channel->close();
            $this->channel = null;
        }

        $this->client = null;
    }

    protected function createChannel(): \Grpc\Channel
    {
        $target = $this->daprHost . ':' . $this->daprPort;

        $opts = [
            'grpc.keepalive_time_ms' => 60000,
            'grpc.keepalive_timeout_ms' => 20000,
            'grpc.max_receive_message_length' => 128 * 1024 * 1024,
            'grpc.max_send_message_length' => 128 * 1024 * 1024,
            'grpc.primary_user_agent' => 'dapr-php-sdk/workflow',
        ];

        if ($this->useTls) {
            $opts['grpc.ssl_target_name_override'] = 'localhost';
        }

        return new \Grpc\Channel($target, $opts);
    }

    protected function hello(): void
    {
        $this->logger->debug('Sending Hello to sidecar');

        $call = $this->client->Hello(new \Google\Protobuf\GPBEmpty());
        $call->wait();

        $this->logger->debug('Hello response received');
    }

    protected function getWorkItems(Registry $registry): void
    {
        $this->logger->debug('Opening GetWorkItems stream');

        $request = new GetWorkItemsRequest();
        $request->setMaxConcurrentOrchestrationWorkItems(self::MAX_CONCURRENT_WORK_ITEMS);
        $request->setMaxConcurrentActivityWorkItems(self::MAX_CONCURRENT_WORK_ITEMS);

        $stream = new \Grpc\ServerStreamingCall(
            $this->channel,
            '/TaskHubSidecarService/GetWorkItems',
            \Grpc\GPBEncode::GRPC_CODEC_PROTOBUF,
        );

        $stream->start($request);

        while (!$this->stopWorker && ($response = $stream->read()) !== null) {
            /** @var WorkItem $response */
            $this->processWorkItem($response, $registry);
        }

        $stream->close();
    }

    private function processWorkItem(WorkItem $workItem, Registry $registry): void
    {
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
            if ($workItem->hasOrchestratorRequest()) {
                $this->executeOrchestrator($workItem, $registry);
            } elseif ($workItem->hasActivityRequest()) {
                $this->executeActivity($workItem, $registry);
            } else {
                $this->logger->debug('Ignoring non-orchestrator/activity work item', [
                    'type' => $workItem->getRequest(),
                ]);
            }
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

    private function executeOrchestrator(WorkItem $workItem, Registry $registry): void
    {
        $orchestratorRequest = $workItem->getOrchestratorRequest();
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
                throw new \RuntimeException("Orchestrator '$orchestratorName' is not registered.");
            }

            $orchestrator = $registry->getOrchestrator($orchestratorName);
            $executor = new OrchestrationExecutor($instanceId);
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

    private function executeActivity(WorkItem $workItem, Registry $registry): void
    {
        $activityRequest = $workItem->getActivityRequest();
        $name = $activityRequest->getName();
        $instanceId = $activityRequest->getOrchestrationInstance()->getInstanceId();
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
                throw new \RuntimeException("Activity '$name' is not registered.");
            }

            $activity = $registry->getActivity($name);

            $context = new ActivityContext(
                activityName: $name,
                instanceId: $instanceId,
                taskId: $taskId,
                input: $input,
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
        string $completionToken,
        ?OrchestrationResult $result,
        ?\Throwable $error = null,
    ): void {
        $this->logger->debug('Completing orchestrator task', [
            'instanceId' => $instanceId,
            'hasResult' => $result !== null,
            'hasError' => $error !== null,
        ]);

        $response = new OrchestratorResponse();
        $response->setInstanceId($instanceId);
        $response->setCompletionToken($completionToken);

        if ($result !== null) {
            foreach ($result->actions as $taskId => $action) {
                $protoAction = new OrchestratorAction();
                $protoAction->setId($taskId);

                match ($action['type']) {
                    'scheduleTask' => $protoAction->setScheduleTask(
                        new ScheduleTaskAction()
                            ->setName($action['name'])
                            ->setInput($this->encodeJsonValue($action['input'])),
                    ),
                    'createTimer' => $protoAction->setCreateTimer(
                        new CreateTimerAction()
                            ->setFireAt(
                                new \Google\Protobuf\Timestamp()->setFromDatetime(
                                    new \DateTimeImmutable($action['fireAt']),
                                ),
                            ),
                    ),
                    'completeOrchestration' => $protoAction->setCompleteOrchestration(
                        new CompleteOrchestrationAction()
                            ->setOrchestrationStatus(
                                OrchestrationStatus::{strtoupper($action['status'] ?? 'completed')},
                            )
                            ->setResult($this->encodeJsonValue($action['result'])),
                    ),
                    default => $this->logger->warning("Unknown action type: {$action['type']}"),
                };

                $response->getActions()->append($protoAction);
            }

            if ($result->customStatus !== null) {
                $response->setCustomStatus($this->encodeJsonValue($result->customStatus));
            }
        }

        if ($error !== null) {
            $failureDetails = new TaskFailureDetails();
            $failureDetails->setErrorType($error::class);
            $failureDetails->setErrorMessage($error->getMessage());

            $completeAction = new CompleteOrchestrationAction();
            $completeAction->setOrchestrationStatus(OrchestrationStatus::ORCHESTRATION_STATUS_FAILED);
            $completeAction->setFailureDetails($failureDetails);

            $protoAction = new OrchestratorAction();
            $protoAction->setId(0);
            $protoAction->setCompleteOrchestration($completeAction);
            $response->getActions()->append($protoAction);
        }

        $call = $this->client->CompleteOrchestratorTask($response);
        $call->wait();

        $this->logger->debug('Orchestrator task completed', ['instanceId' => $instanceId]);
    }

    private function handleContinueAsNew(string $instanceId, string $completionToken, ContinueAsNewException $e): void
    {
        $this->logger->info('Workflow continuing as new instance', [
            'instanceId' => $instanceId,
        ]);

        $response = new OrchestratorResponse();
        $response->setInstanceId($instanceId);
        $response->setCompletionToken($completionToken);

        $protoAction = new OrchestratorAction();
        $protoAction->setId(0);
        $protoAction->setCompleteOrchestration(
            new CompleteOrchestrationAction()
                ->setOrchestrationStatus(OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW)
                ->setResult($this->encodeJsonValue($e->newInput)),
        );
        $response->getActions()->append($protoAction);

        $call = $this->client->CompleteOrchestratorTask($response);
        $call->wait();

        $this->logger->debug('ContinueAsNew completed', ['instanceId' => $instanceId]);
    }

    private function completeActivityTask(
        string $instanceId,
        int $taskId,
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

        $response = new ActivityResponse();
        $response->setInstanceId($instanceId);
        $response->setTaskId($taskId);
        $response->setCompletionToken($completionToken);

        if ($error !== null) {
            $failureDetails = new TaskFailureDetails();
            $failureDetails->setErrorType($error::class);
            $failureDetails->setErrorMessage($error->getMessage());
            $response->setFailureDetails($failureDetails);
        } else {
            $response->setResult($this->encodeJsonValue($result));
        }

        $call = $this->client->CompleteActivityTask($response);
        $call->wait();

        $this->logger->debug('Activity task completed', [
            'instanceId' => $instanceId,
            'taskId' => $taskId,
        ]);
    }

    /** @return array<int, array{type: string, ...}> */
    private function convertHistoryEvents(iterable $events): array
    {
        $result = [];
        foreach ($events as $event) {
            $result[] = $this->convertHistoryEvent($event);
        }
        return $result;
    }

    private function convertHistoryEvent(HistoryEvent $event): array
    {
        $type = $event->getEventType();
        $data = ['type' => $type, 'eventId' => $event->getEventId()];

        return match ($type) {
            'executionStarted' => $this->convertExecutionStartedEvent($event->getExecutionStarted(), $data),
            'executionCompleted' => $this->convertExecutionCompletedEvent($event->getExecutionCompleted(), $data),
            'executionTerminated' => $data,
            'taskScheduled' => $this->convertTaskScheduledEvent($event->getTaskScheduled(), $data),
            'taskCompleted' => $this->convertTaskCompletedEvent($event->getTaskCompleted(), $data),
            'taskFailed' => $this->convertTaskFailedEvent($event->getTaskFailed(), $data),
            'timerCreated' => $this->convertTimerCreatedEvent($event->getTimerCreated(), $data),
            'timerFired' => $this->convertTimerFiredEvent($event->getTimerFired(), $data),
            'eventRaised' => $this->convertEventRaisedEvent($event->getEventRaised(), $data),
            'executionSuspended' => $data,
            'executionResumed' => $data,
            default => $data,
        };
    }

    private function convertExecutionStartedEvent(ExecutionStartedEvent $event, array $data): array
    {
        $data['name'] = $event->getName();
        $data['input'] = $this->decodeJsonValue($event->getInputUnwrapped());
        if ($event->hasOrchestrationInstance()) {
            $data['instanceId'] = $event->getOrchestrationInstance()->getInstanceId();
        }
        if ($event->hasScheduledStartTimestamp()) {
            $data['scheduledTime'] = (new \DateTimeImmutable('@' . $event->getScheduledStartTimestamp()->getSeconds()))->format('c');
        }
        return $data;
    }

    private function convertExecutionCompletedEvent(ExecutionCompletedEvent $event, array $data): array
    {
        $data['orchestrationStatus'] = OrchestrationStatus::name($event->getOrchestrationStatus());
        $data['result'] = $this->decodeJsonValue($event->getResultUnwrapped());
        if ($event->hasFailureDetails()) {
            $data['failureDetails'] = $this->convertFailureDetails($event->getFailureDetails());
        }
        return $data;
    }

    private function convertTaskScheduledEvent(TaskScheduledEvent $event, array $data): array
    {
        $data['name'] = $event->getName();
        $data['input'] = $this->decodeJsonValue($event->getInputUnwrapped());
        return $data;
    }

    private function convertTaskCompletedEvent(TaskCompletedEvent $event, array $data): array
    {
        $data['taskId'] = $event->getTaskScheduledId();
        $data['result'] = $this->decodeJsonValue($event->getResultUnwrapped());
        return $data;
    }

    private function convertTaskFailedEvent(TaskFailedEvent $event, array $data): array
    {
        $data['taskId'] = $event->getTaskScheduledId();
        if ($event->hasFailureDetails()) {
            $data['failureDetails'] = $this->convertFailureDetails($event->getFailureDetails());
        }
        return $data;
    }

    private function convertTimerCreatedEvent(TimerCreatedEvent $event, array $data): array
    {
        $data['fireAt'] = $event->getFireAt()->serializeToString();
        return $data;
    }

    private function convertTimerFiredEvent(TimerFiredEvent $event, array $data): array
    {
        $data['timerId'] = $event->getTimerId();
        $data['fireAt'] = $event->getFireAt()->serializeToString();
        return $data;
    }

    private function convertEventRaisedEvent(EventRaisedEvent $event, array $data): array
    {
        $data['eventName'] = $event->getName();
        $data['data'] = $this->decodeJsonValue($event->getInputUnwrapped());
        return $data;
    }

    private function convertFailureDetails(TaskFailureDetails $details): array
    {
        return [
            'errorType' => $details->getErrorType(),
            'errorMessage' => $details->getErrorMessage(),
            'stackTrace' => $details->getStackTraceUnwrapped(),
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

    private function extractOrchestratorName(array $pastEvents, array $newEvents): string
    {
        foreach (array_merge($pastEvents, $newEvents) as $event) {
            if ($event['type'] === 'executionStarted') {
                return $event['name'] ?? '';
            }
        }
        return '';
    }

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
