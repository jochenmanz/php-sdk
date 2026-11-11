<?php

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

    public function testConstructWithNamedArguments()
    {
        $runtime = new WorkflowRuntime(
            daprHost: 'dapr.internal',
            daprPort: '50002',
            useTls: true,
            logger: new NullLogger(),
        );

        $this->assertFalse($runtime->isRunning());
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

    public function testCreateWithoutOptions()
    {
        $this->assertFalse(WorkflowRuntime::create()->isRunning());
    }

    public function testCreateWithEmptyOptions()
    {
        $this->assertFalse(WorkflowRuntime::create([])->isRunning());
    }

    public function testCreateWithPartialOptions()
    {
        $runtime = WorkflowRuntime::create(['daprHost' => 'dapr.internal']);

        $this->assertFalse($runtime->isRunning());
    }

    public function testCreateWithAllOptions()
    {
        $runtime = WorkflowRuntime::create([
            'daprHost' => 'dapr.internal',
            'daprPort' => '50002',
            'useTls' => true,
            'logger' => new NullLogger(),
        ]);

        $this->assertFalse($runtime->isRunning());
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
}
