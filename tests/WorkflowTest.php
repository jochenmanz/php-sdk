<?php

use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Class WorkflowTest
 */
class WorkflowTest extends DaprTests
{
    public function testStartWorkflow()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(200, body: json_encode(['instanceID' => 'test-instance-123']))
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $instanceId = $client->startWorkflow(
            workflowName: 'OrderProcessingWorkflow',
            input: ['orderId' => 123],
            instanceId: 'test-instance-123'
        );

        $this->assertSame('test-instance-123', $instanceId);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/OrderProcessingWorkflow/start', $request);
        $this->assertRequestQueryString('instanceID=test-instance-123', $request);
        $this->assertRequestBody(json_encode(['orderId' => 123]), $request);
    }

    public function testStartWorkflowWithoutInput()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(200, body: json_encode(['instanceID' => 'auto-generated-id']))
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $instanceId = $client->startWorkflow(
            workflowName: 'SimpleWorkflow'
        );

        $this->assertSame('auto-generated-id', $instanceId);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/SimpleWorkflow/start', $request);
        $this->assertRequestQueryString('', $request);
    }

    public function testGetWorkflowState()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(200, body: json_encode([
                    'instanceID' => 'test-instance-123',
                    'workflowName' => 'OrderProcessingWorkflow',
                    'runtimeStatus' => 'RUNNING',
                    'createdAt' => '2024-01-15T10:30:00Z',
                    'lastUpdatedAt' => '2024-01-15T10:30:00Z',
                    'properties' => ['key' => 'value']
                ]))
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $state = $client->getWorkflowState('test-instance-123');

        $this->assertInstanceOf(WorkflowState::class, $state);
        $this->assertSame('test-instance-123', $state->instanceId);
        $this->assertSame('OrderProcessingWorkflow', $state->workflowName);
        $this->assertSame(WorkflowStatus::RUNNING, $state->runtimeStatus);
        $this->assertSame(['key' => 'value'], $state->properties);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123', $request);
    }

    public function testTerminateWorkflow()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->terminateWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/terminate', $request);
    }

    public function testPauseWorkflow()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->pauseWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/pause', $request);
    }

    public function testResumeWorkflow()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->resumeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/resume', $request);
    }

    public function testPurgeWorkflow()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->purgeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/purge', $request);
    }

    public function testRaiseWorkflowEvent()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->raiseWorkflowEvent(
            instanceId: 'test-instance-123',
            eventName: 'approval_received',
            eventData: ['approved' => true]
        );

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/raiseEvent/approval_received', $request);
        $this->assertRequestBody(json_encode(['approved' => true]), $request);
    }

    public function testRaiseWorkflowEventWithoutData()
    {
        $stack = $this->get_http_client_stack(
            [
                new Response(202)
            ]
        );
        $client = $this->get_new_client_with_http($stack->client);

        $client->raiseWorkflowEvent(
            instanceId: 'test-instance-123',
            eventName: 'approval_received'
        );

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/raiseEvent/approval_received', $request);
    }

    public function testWorkflowStatusEnum()
    {
        $this->assertSame('RUNNING', WorkflowStatus::RUNNING->value);
        $this->assertSame('COMPLETED', WorkflowStatus::COMPLETED->value);
        $this->assertSame('CONTINUED_AS_NEW', WorkflowStatus::CONTINUED_AS_NEW->value);
        $this->assertSame('FAILED', WorkflowStatus::FAILED->value);
        $this->assertSame('CANCELED', WorkflowStatus::CANCELED->value);
        $this->assertSame('TERMINATED', WorkflowStatus::TERMINATED->value);
        $this->assertSame('PENDING', WorkflowStatus::PENDING->value);
        $this->assertSame('SUSPENDED', WorkflowStatus::SUSPENDED->value);

        $this->assertSame(WorkflowStatus::RUNNING, WorkflowStatus::from('RUNNING'));
        $this->assertSame(WorkflowStatus::COMPLETED, WorkflowStatus::from('COMPLETED'));
    }

    public function testWorkflowStateImmutability()
    {
        $state = new WorkflowState(
            instanceId: 'test-123',
            workflowName: 'TestWorkflow',
            runtimeStatus: WorkflowStatus::RUNNING,
            createdAt: new \DateTimeImmutable('2024-01-15T10:30:00Z'),
            lastUpdatedAt: new \DateTimeImmutable('2024-01-15T10:30:00Z'),
            properties: ['key' => 'value']
        );

        $this->assertSame('test-123', $state->instanceId);
        $this->assertSame('TestWorkflow', $state->workflowName);
        $this->assertSame(WorkflowStatus::RUNNING, $state->runtimeStatus);
        $this->assertSame(['key' => 'value'], $state->properties);
    }

    public function testWorkerRetriesAfterFirstFailure()
    {
        $worker = new \Dapr\Workflow\Runtime\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
        $worker->setHelloFailCount(1);
        $worker->setShouldStopAfterHello(true);

        $registry = new \Dapr\Workflow\Runtime\Registry();
        $worker->start($registry);

        $this->assertSame(2, $worker->getHelloCallCount());
    }

    public function testWorkerRetriesMultipleFailures()
    {
        $worker = new \Dapr\Workflow\Runtime\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
        $worker->setHelloFailCount(3);
        $worker->setShouldStopAfterHello(true);

        $registry = new \Dapr\Workflow\Runtime\Registry();
        $worker->start($registry);

        $this->assertSame(4, $worker->getHelloCallCount());
    }

    public function testWorkerThrowsAfterMaxRetries()
    {
        $worker = new \Dapr\Workflow\Runtime\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
        $worker->setHelloFailCount(5);

        $registry = new \Dapr\Workflow\Runtime\Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Simulated hello failure #5');
        $worker->start($registry);
    }
}
