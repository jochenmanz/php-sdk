<?php

declare(strict_types=1);

use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

/**
 * What the worker does with a work item's outcome. The application outcome is decided once; submitting it is a
 * separate step. A completion RPC that fails is a transport fault for the reconnect loop to recover, so it must never
 * be answered with a second completion that claims the application failed.
 */
// @mago-expect lint:too-many-methods — one test per outcome and delivery path
class WorkflowCompletionDeliveryTest extends TestCase
{
    public function testSuccessfulOrchestratorIsSubmittedOnceWhenTheSendFails(): void
    {
        $worker = $this->workerWhoseSendsFail($transportFault = new RuntimeException('connection lost'));

        $this->assertSame($transportFault, $this->escapedFrom(fn() => $this->runOrchestrator($worker, 'Done')));

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
            $responses[0]->getActions()[0]->getCompleteWorkflow()->getWorkflowStatus(),
        );
    }

    public function testContinuedAsNewOrchestratorIsSubmittedOnceWhenTheSendFails(): void
    {
        $worker = $this->workerWhoseSendsFail($transportFault = new RuntimeException('connection lost'));

        $this->assertSame($transportFault, $this->escapedFrom(fn() => $this->runOrchestrator($worker, 'Loop')));

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
            $responses[0]->getActions()[0]->getCompleteWorkflow()->getWorkflowStatus(),
        );
    }

    public function testFailedOrchestratorIsSubmittedOnceWhenTheSendFails(): void
    {
        $worker = $this->workerWhoseSendsFail($transportFault = new RuntimeException('connection lost'));

        $this->assertSame($transportFault, $this->escapedFrom(fn() => $this->runOrchestrator($worker, 'Broken')));

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $failure = $responses[0]->getActions()[0]->getCompleteWorkflow()->getFailureDetails();
        $this->assertSame('the application failed', $failure->getErrorMessage());
    }

    public function testSuccessfulActivityIsSubmittedOnceWhenTheSendFails(): void
    {
        $worker = $this->workerWhoseSendsFail($transportFault = new RuntimeException('connection lost'));

        $this->assertSame($transportFault, $this->escapedFrom(fn() => $this->runActivity($worker, 'Charge')));

        $responses = $worker->getActivityResponses();
        $this->assertCount(1, $responses);
        $this->assertNull($responses[0]->getFailureDetails());
        $this->assertSame('"charged"', $responses[0]->getResult()->getValue());
    }

    public function testFailedActivityIsSubmittedOnceWhenTheSendFails(): void
    {
        $worker = $this->workerWhoseSendsFail($transportFault = new RuntimeException('connection lost'));

        $this->assertSame($transportFault, $this->escapedFrom(fn() => $this->runActivity($worker, 'Broken')));

        $responses = $worker->getActivityResponses();
        $this->assertCount(1, $responses);
        $this->assertSame('the application failed', $responses[0]->getFailureDetails()->getErrorMessage());
    }

    public function testTransportFaultReachesTheReconnectLoopWithoutAFailureSubstitute(): void
    {
        $worker = $this->workerWhoseSendsFail(new RuntimeException('connection lost'));
        $worker->setShouldStopAfterHello(true);
        $worker->queueWorkItem($this->workflowItem('Done'));

        $worker->start(self::registry());

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
            $responses[0]->getActions()[0]->getCompleteWorkflow()->getWorkflowStatus(),
        );
    }

    public function testOutputThatCannotBeSerializedFailsTheOrchestratorOnce(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $this->runOrchestrator($worker, 'Unserializable');

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $failure = $responses[0]->getActions()[0]->getCompleteWorkflow()->getFailureDetails();
        $this->assertSame('cannot serialize', $failure->getErrorMessage());
    }

    public function testResultThatCannotBeSerializedFailsTheActivityOnce(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $this->runActivity($worker, 'Unserializable');

        $responses = $worker->getActivityResponses();
        $this->assertCount(1, $responses);
        $this->assertSame('cannot serialize', $responses[0]->getFailureDetails()->getErrorMessage());
        $this->assertNull($responses[0]->getResult());
    }

    public function testInvalidJsonResultsFailBothWorkItems(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $this->runOrchestrator($worker, 'InvalidJson');
        $this->runActivity($worker, 'InvalidJson');

        $workflows = $worker->getWorkflowResponses();
        $activities = $worker->getActivityResponses();
        $this->assertCount(1, $workflows);
        $this->assertCount(1, $activities);

        $completion = $workflows[0]->getActions()[0]->getCompleteWorkflow();
        $this->assertSame(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED, $completion->getWorkflowStatus());
        $this->assertSame(JsonException::class, $completion->getFailureDetails()->getErrorType());
        $this->assertNull($completion->getResult());
        $this->assertSame(JsonException::class, $activities[0]->getFailureDetails()->getErrorType());
        $this->assertNull($activities[0]->getResult());
    }

    public function testNullResultsCompleteBothWorkItems(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $this->runOrchestrator($worker, 'NullResult');
        $this->runActivity($worker, 'NullResult');

        $workflows = $worker->getWorkflowResponses();
        $activities = $worker->getActivityResponses();
        $this->assertCount(1, $workflows);
        $this->assertCount(1, $activities);

        $completion = $workflows[0]->getActions()[0]->getCompleteWorkflow();
        $this->assertSame(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED, $completion->getWorkflowStatus());
        $this->assertNull($completion->getFailureDetails());
        $this->assertNull($completion->getResult());
        $this->assertNull($activities[0]->getFailureDetails());
        $this->assertNull($activities[0]->getResult());
    }

    private static function registry(): Registry
    {
        $unserializable = new class implements JsonSerializable {
            #[\Override]
            public function jsonSerialize(): never
            {
                throw new RuntimeException('cannot serialize');
            }
        };
        $registry = new Registry();
        $registry->addNamedOrchestrator('Done', static fn() => 'finished');
        $registry->addNamedOrchestrator('Loop', static function (WorkflowContext $ctx): never {
            $ctx->continueAsNew(['round' => 2]);
        });
        $registry->addNamedOrchestrator('Broken', static function (): never {
            throw new RuntimeException('the application failed');
        });
        $registry->addNamedOrchestrator('Unserializable', static fn() => $unserializable);
        $registry->addNamedActivity('Charge', static fn() => 'charged');
        $registry->addNamedActivity('Broken', static function (): never {
            throw new RuntimeException('the application failed');
        });
        $registry->addNamedActivity('Unserializable', static fn() => $unserializable);

        $registry->addNamedOrchestrator('InvalidJson', static fn() => NAN);
        $registry->addNamedActivity('InvalidJson', static fn() => "\xff");
        $registry->addNamedOrchestrator('NullResult', static fn(): null => null);
        $registry->addNamedActivity('NullResult', static fn(): null => null);

        return $registry;
    }

    private function workerWhoseSendsFail(Throwable $fault): TestableTaskHubGrpcWorker
    {
        $worker = new TestableTaskHubGrpcWorker();
        $worker->failSendsWith($fault);

        return $worker;
    }

    private function escapedFrom(Closure $run): Throwable
    {
        try {
            $run();
        } catch (Throwable $escaped) {
            return $escaped;
        }

        $this->fail('The failed send must escape the work item.');
    }

    private function runOrchestrator(TestableTaskHubGrpcWorker $worker, string $name): void
    {
        $worker->processWorkItemForTest($this->workflowItem($name), self::registry());
    }

    private function runActivity(TestableTaskHubGrpcWorker $worker, string $name): void
    {
        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setActivityRequest(new Proto\ActivityRequest()->setName($name))
                ->setCompletionToken('token'),
            self::registry(),
        );
    }

    private function workflowItem(string $name): Proto\WorkItem
    {
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('wf-1')
            ->setNewEvents([
                new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName($name)),
            ]);

        return new Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('token');
    }
}
