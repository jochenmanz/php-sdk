<?php

declare(strict_types=1);

use Dapr\Client\Grpc\RpcInvoker;
use Dapr\Exceptions\DaprException;
use Dapr\Workflow\Proto;
use Dapr\Workflow\WorkflowClient;
use Google\Protobuf\Timestamp;
use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\TestCase;

final class WorkflowClientTest extends TestCase
{
    public function testEnvironmentFactoryExplainsTheOptionalGrpcDependency(): void
    {
        if (extension_loaded('grpc')) {
            self::markTestSkipped('This regression protects installations without ext-grpc.');
        }
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('ext-grpc');
        WorkflowClient::fromEnvironment();
    }

    public function testHistoryPreservesOrderEventIdsTimestampAndPayloadWithoutProtobufObjects(): void
    {
        $timestamp = new Timestamp();
        $timestamp->mergeFromJsonString('"2026-01-02T03:04:05.123456Z"');
        $event = new Proto\HistoryEvent();
        $event->setEventId(42);
        $event->setTimestamp($timestamp);
        $task = new Proto\TaskScheduledEvent();
        $task->setName('Charge');
        $task->setInputUnwrapped('{"amount":5}');
        $event->setTaskScheduled($task);
        $response = new Proto\GetInstanceHistoryResponse();
        $response->setEvents([$event, new Proto\HistoryEvent()->setEventId(-1)]);
        $rpc = $this->createMock(RpcInvoker::class);
        $rpc
            ->expects(self::exactly(2))
            ->method('unary')
            ->willReturnCallback(static function ($method, $request, $responseType) use ($response) {
                self::assertSame('/TaskHubSidecarService/GetInstanceHistory', $method);
                self::assertSame('source/with spaces', $request->getInstanceId());
                self::assertSame(Proto\GetInstanceHistoryResponse::class, $responseType);
                return Create::promiseFor($response);
            });
        $client = new WorkflowClient($rpc);
        $history = $client->getWorkflowHistory('source/with spaces');
        self::assertEquals($history, $client->getWorkflowHistoryAsync('source/with spaces')->wait());
        self::assertSame('source/with spaces', $history->instanceId);
        self::assertSame([42, -1], array_column($history->events, 'eventId'));
        self::assertSame('taskScheduled', $history->events[0]->type);
        self::assertSame('2026-01-02T03:04:05.123456+00:00', $history->events[0]->timestamp->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('Charge', $history->events[0]->data['name']);
        self::assertSame('{"amount":5}', $history->events[0]->data['input']);
        self::assertNull($history->events[1]->timestamp);
    }

    public function testListingPassesOpaqueTokenAndPrefixAndPreservesOptionalFieldPresence(): void
    {
        $rpc = $this->createMock(RpcInvoker::class);
        $requests = [];
        $rpc
            ->expects(self::exactly(3))
            ->method('unary')
            ->willReturnCallback(static function ($method, $request, $responseType) use (&$requests) {
                self::assertSame('/TaskHubSidecarService/ListInstanceIDs', $method);
                self::assertSame(Proto\ListInstanceIDsResponse::class, $responseType);
                $requests[] = $request;
                $response = new Proto\ListInstanceIDsResponse();
                $response->setInstanceIds(['order-2']);
                if (count($requests) === 1) {
                    $response->setContinuationToken('opaque/+==');
                }
                return Create::promiseFor($response);
            });
        $client = new WorkflowClient($rpc);
        $first = $client->listWorkflowInstances();
        $last = $client->listWorkflowInstancesAsync(2, $first->continuationToken, 'order-')->wait();
        self::assertSame(['order-2'], $first->instanceIds);
        self::assertFalse($requests[0]->hasPageSize());
        self::assertFalse($requests[0]->hasContinuationToken());
        self::assertFalse($requests[0]->hasInstanceIdPrefix());
        self::assertSame(2, $requests[1]->getPageSize());
        self::assertSame('opaque/+==', $requests[1]->getContinuationToken());
        self::assertSame('order-', $requests[1]->getInstanceIdPrefix());
        self::assertNull($last->continuationToken);
        self::assertEquals($last, $client->listWorkflowInstances(2, $first->continuationToken, 'order-'));
    }

    public function testRerunReturnsSidecarAssignedIdentityAndExplicitNullInputOverride(): void
    {
        $rpc = $this->createMock(RpcInvoker::class);
        $requests = [];
        $rpc
            ->expects(self::exactly(2))
            ->method('unary')
            ->willReturnCallback(static function ($method, $request, $responseType) use (&$requests) {
                self::assertSame('/TaskHubSidecarService/RerunWorkflowFromEvent', $method);
                self::assertSame(Proto\RerunWorkflowFromEventResponse::class, $responseType);
                $requests[] = $request;
                return Create::promiseFor(new Proto\RerunWorkflowFromEventResponse([
                    'newInstanceID' => 'assigned-by-sidecar',
                    'staged' => true,
                ]));
            });
        $client = new WorkflowClient($rpc);
        $result = $client->rerunWorkflow('source', 17);
        self::assertSame('assigned-by-sidecar', $result->newInstanceId);
        self::assertTrue($result->staged);
        self::assertSame('source', $requests[0]->getSourceInstanceID());
        self::assertSame(17, $requests[0]->getEventID());
        self::assertFalse($requests[0]->hasNewInstanceID());
        self::assertFalse($requests[0]->getOverwriteInput());
        self::assertFalse($requests[0]->hasInput());
        self::assertEquals($result, $client->rerunWorkflowAsync('source', 17, 'fork', null, true, 'child')->wait());
        self::assertSame('fork', $requests[1]->getNewInstanceID());
        self::assertSame('child', $requests[1]->getNewChildWorkflowInstanceID());
        self::assertTrue($requests[1]->getOverwriteInput());
        self::assertSame('null', $requests[1]->getInputUnwrapped());
    }

    public function testTransportRejectionIsPreservedForSyncAndAsyncCalls(): void
    {
        $failure = new DaprException('denied');
        $rpc = $this->createMock(RpcInvoker::class);
        $rpc->method('unary')->willReturnCallback(static fn() => Create::rejectionFor($failure));
        $client = new WorkflowClient($rpc);
        foreach ([
            static fn() => $client->getWorkflowHistory('missing'),
            static fn() => $client->listWorkflowInstancesAsync()->wait(),
            static fn() => $client->rerunWorkflow('source', 2),
        ] as $call) {
            try {
                $call();
                self::fail('Expected the transport failure.');
            } catch (DaprException $exception) {
                self::assertSame($failure, $exception);
            }
        }
    }

    public function testUnsignedFieldValidationRejectsValuesThatProtobufWouldWrap(): void
    {
        $rpc = $this->createMock(RpcInvoker::class);
        $rpc->expects(self::never())->method('unary');
        $client = new WorkflowClient($rpc);
        foreach ([
            static fn() => $client->listWorkflowInstances(0),
            static fn() => $client->listWorkflowInstances(-1),
            static fn() => $client->listWorkflowInstances(4_294_967_296),
            static fn() => $client->rerunWorkflow('source', -1),
            static fn() => $client->rerunWorkflow('source', 4_294_967_296),
        ] as $call) {
            try {
                $call();
                self::fail('Expected invalid unsigned field.');
            } catch (InvalidArgumentException) {
            }
        }
    }
}
