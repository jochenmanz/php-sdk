<?php

use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowRuntime;
use Psr\Log\NullLogger;

require_once __DIR__ . '/DaprTests.php';

class WorkflowRuntimeTest extends DaprTests
{
    public function testConstructWithDefaults()
    {
        $runtime = new WorkflowRuntime();

        $this->assertFalse($runtime->isRunning());
        $this->assertInstanceOf(Registry::class, $runtime->getRegistry());
    }

    public function testStartReportsMissingGrpcExtensionWithoutStartingTheWorker()
    {
        if (extension_loaded('grpc')) {
            $this->markTestSkipped('Needs an environment without ext-grpc.');
        }

        $runtime = new WorkflowRuntime();

        try {
            $runtime->start();
            $this->fail('start() must refuse to run without ext-grpc.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ext-grpc', $e->getMessage());
        }

        $this->assertFalse($runtime->isRunning());
    }

    public function testCreateWithPartialOptions()
    {
        $runtime = WorkflowRuntime::create(['daprHost' => 'dapr.internal']);

        $this->assertFalse($runtime->isRunning());
    }

    public function testCreateWithAllConnectionOptions(): void
    {
        $runtime = WorkflowRuntime::create([
            'daprHost' => 'dapr.internal',
            'daprPort' => '50002',
            'useTls' => true,
            'logger' => new NullLogger(),
        ]);
        self::assertFalse($runtime->isRunning());
    }

    public function testRegistrationsReachRegistry()
    {
        $runtime = WorkflowRuntime::create();
        $workflow = static fn() => null;
        $activity = static fn() => null;

        $runtime->registerWorkflow('Flow', $workflow);
        $runtime->registerActivity('Step', $activity);

        $this->assertSame($workflow, $runtime->getRegistry()->getOrchestrator('Flow'));
        $this->assertSame($activity, $runtime->getRegistry()->getActivity('Step'));
    }

    public function testRunningSpansTheWorkerAndEndsWhenItStopsNormally()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $runtime = new WorkflowRuntime(worker: $worker);
        $runningInsideTheActivity = null;
        $runtime->registerActivity('Stop', static function () use ($runtime, &$runningInsideTheActivity): string {
            $runningInsideTheActivity = $runtime->isRunning();
            $runtime->stop();

            return 'stopped';
        });
        $worker->queueWorkItem($this->activityItem('Stop'));

        $runtime->start();

        $this->assertTrue($runningInsideTheActivity);
        $this->assertFalse($runtime->isRunning());
        $this->assertCount(1, $worker->getActivityResponses());
    }

    public function testRunningEndsWhenTheWorkerGivesUp()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $worker->setHelloFailCount(5);
        $runtime = new WorkflowRuntime(worker: $worker);

        try {
            $runtime->start();
            $this->fail('The worker gives up after repeated failures.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated hello failure #5', $e->getMessage());
        }

        $this->assertFalse($runtime->isRunning());
    }

    public function testRuntimeThatHasRunCannotRestart()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $worker->setShouldStopAfterHello(true);
        $runtime = new WorkflowRuntime(worker: $worker);
        $runtime->start();

        try {
            $runtime->start();
            $this->fail('A stopped worker stays stopped, so a second start() would return without serving.');
        } catch (\Dapr\Exceptions\IllegalStateTransition $e) {
            $this->assertStringContainsString('cannot be restarted', $e->getMessage());
        }

        $this->assertSame(1, $worker->getHelloCallCount());
        $this->assertFalse($runtime->isRunning());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('running');
        $runtime->registerWorkflow('Late', static fn() => null);
    }

    public function testRuntimeThatFailedWhileRunningCannotRestart()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $worker->setHelloFailCount(5);
        $runtime = new WorkflowRuntime(worker: $worker);

        try {
            $runtime->start();
        } catch (\RuntimeException) {
        }

        $this->expectException(\Dapr\Exceptions\IllegalStateTransition::class);
        $this->expectExceptionMessage('cannot be restarted');
        $runtime->start();
    }

    public function testStartWhileRunningIsRejected()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $runtime = new WorkflowRuntime(worker: $worker);
        $rejection = null;
        $runtime->registerActivity('Again', static function () use ($runtime, &$rejection): string {
            try {
                $runtime->start();
            } catch (\Dapr\Exceptions\IllegalStateTransition $e) {
                $rejection = $e->getMessage();
            } finally {
                $runtime->stop();
            }

            return 'done';
        });
        $worker->queueWorkItem($this->activityItem('Again'));

        $runtime->start();

        $this->assertSame('Runtime is already running.', $rejection);
    }

    public function testStopWithoutARunIsANoOp()
    {
        $worker = new TestableTaskHubGrpcWorker();
        $worker->setShouldStopAfterHello(true);
        $runtime = new WorkflowRuntime(worker: $worker);

        $runtime->stop();
        $runtime->start();

        $this->assertSame(1, $worker->getHelloCallCount());
    }

    public function testFailedGrpcCheckLeavesTheRuntimeStartable()
    {
        if (extension_loaded('grpc')) {
            $this->markTestSkipped('Needs an environment without ext-grpc.');
        }

        $runtime = new WorkflowRuntime();

        foreach ([1, 2] as $attempt) {
            try {
                $runtime->start();
                $this->fail('start() must refuse to run without ext-grpc.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('ext-grpc', $e->getMessage(), "Attempt {$attempt}");
            }
        }
    }

    public function testAnUnregisteredActivityFailsTheWorkItemWithAnSdkException()
    {
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->activityItem('Missing'), new Registry());

        $responses = $worker->getActivityResponses();
        $this->assertCount(1, $responses);
        $failure = $responses[0]->getFailureDetails();
        $this->assertSame(\Dapr\Workflow\Runtime\RegistryException::class, $failure->getErrorType());
        $this->assertStringContainsString("Activity 'Missing' is not registered", $failure->getErrorMessage());
    }

    private function activityItem(string $name): Proto\WorkItem
    {
        return new Proto\WorkItem()
            ->setActivityRequest(
                new Proto\ActivityRequest()
                    ->setName($name)
                    ->setTaskId(1),
            )
            ->setCompletionToken('token');
    }
}
