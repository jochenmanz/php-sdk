<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\TaskHubGrpcWorker;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// @mago-expect lint:too-many-methods — one seam per sidecar call the worker makes
class TestableTaskHubGrpcWorker extends TaskHubGrpcWorker
{
    private int $helloCallCount = 0;
    private int $helloFailCount = 0;
    private bool $shouldStopAfterHello = false;
    private int $releaseClientCallCount = 0;
    private bool $stopCalled = false;

    /** @var list<\Dapr\Workflow\Proto\WorkItem> Work items the next stream would deliver, in order */
    private array $queuedWorkItems = [];

    /** @var list<\Dapr\Workflow\Proto\WorkflowResponse> Orchestrator responses that would go to the sidecar */
    private array $workflowResponses = [];

    /** @var list<\Dapr\Workflow\Proto\ActivityResponse> Activity responses that would go to the sidecar */
    private array $activityResponses = [];

    private ?\Throwable $sendFailure = null;

    public function __construct(
        string $daprHost = 'localhost',
        string $daprPort = '50001',
        bool $useTls = false,
        null|LoggerInterface $logger = null,
    ) {
        parent::__construct($daprHost, $daprPort, $useTls, $logger ?? new NullLogger());
    }

    public function setHelloFailCount(int $count): void
    {
        $this->helloFailCount = $count;
    }

    public function setShouldStopAfterHello(bool $stop): void
    {
        $this->shouldStopAfterHello = $stop;
    }

    /**
     * Make every completion RPC fail after the worker handed it over, like a lost connection: the attempt stays
     * recorded in `getWorkflowResponses()` / `getActivityResponses()`.
     */
    public function failSendsWith(\Throwable $failure): void
    {
        $this->sendFailure = $failure;
    }

    public function getHelloCallCount(): int
    {
        return $this->helloCallCount;
    }

    public function getReleaseClientCallCount(): int
    {
        return $this->releaseClientCallCount;
    }

    public function queueWorkItem(\Dapr\Workflow\Proto\WorkItem $workItem): void
    {
        $this->queuedWorkItems[] = $workItem;
    }

    public function convertHistoryEventForTest(\Dapr\Workflow\Proto\HistoryEvent $event): array
    {
        return $this->convertHistoryEvent($event);
    }

    public function processWorkItemForTest(\Dapr\Workflow\Proto\WorkItem $workItem, Registry $registry): void
    {
        $this->processWorkItem($workItem, $registry);
    }

    /**
     * @return list<\Dapr\Workflow\Proto\WorkflowResponse>
     */
    public function getWorkflowResponses(): array
    {
        return $this->workflowResponses;
    }

    /**
     * @return list<\Dapr\Workflow\Proto\ActivityResponse>
     */
    public function getActivityResponses(): array
    {
        return $this->activityResponses;
    }

    #[\Override]
    protected function sendWorkflowResponse(\Dapr\Workflow\Proto\WorkflowResponse $response): void
    {
        $this->workflowResponses[] = $response;
        if ($this->sendFailure !== null) {
            throw $this->sendFailure;
        }
    }

    #[\Override]
    protected function sendActivityResponse(\Dapr\Workflow\Proto\ActivityResponse $response): void
    {
        $this->activityResponses[] = $response;
        if ($this->sendFailure !== null) {
            throw $this->sendFailure;
        }
    }

    #[\Override]
    protected function initializeClient(): void
    {
        // Skip gRPC client initialization in tests
    }

    #[\Override]
    protected function retryDelayMs(int $retryCount): int
    {
        return 0;
    }

    #[\Override]
    protected function hello(): void
    {
        $this->helloCallCount++;

        if ($this->helloCallCount <= $this->helloFailCount) {
            throw new \RuntimeException("Simulated hello failure #{$this->helloCallCount}");
        }
    }

    #[\Override]
    public function stop(): void
    {
        $this->stopCalled = true;
        parent::stop();
    }

    #[\Override]
    protected function releaseClient(): void
    {
        $this->releaseClientCallCount++;
        parent::releaseClient();
    }

    /**
     * Delivers the queued work items like the real stream does: the worker stops after the item that requested it.
     */
    #[\Override]
    protected function getWorkItems(Registry $registry): void
    {
        if ($this->shouldStopAfterHello) {
            $this->stop();
        }

        while ($this->queuedWorkItems !== []) {
            $this->processWorkItem(array_shift($this->queuedWorkItems), $registry);
            if ($this->stopCalled) {
                return;
            }
        }
    }
}
