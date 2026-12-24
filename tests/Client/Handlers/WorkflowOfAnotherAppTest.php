<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Workflows that another app owns, and workflows that start later.
 */
class WorkflowOfAnotherAppTest extends TestCase
{
    private const string START = 'dapr.proto.runtime.v1.Dapr/StartWorkflowBeta1';

    private const string RERUN = 'TaskHubSidecarService/RerunWorkflowFromEvent';

    private FakeSidecar $sidecar;

    private WorkflowHandler $workflows;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->workflows = $this->sidecar->client()->workflow;
        $state = ['instanceID' => 'a', 'runtimeStatus' => 'COMPLETED', 'createdAt' => '2026-01-01T00:00:00Z', 'lastUpdatedAt' => '2026-01-01T00:00:00Z'];
        $this->sidecar->respond('GET', '/v1.0/workflows/dapr/a', $state);
        $this->sidecar->respond('POST', '/v1.0/workflows/dapr/Checkout/start', ['instanceID' => 'a']);
        foreach (['raiseEvent/paid', 'pause', 'resume', 'terminate', 'purge'] as $operation) {
            $this->sidecar->respond('POST', "/v1.0/workflows/dapr/a/{$operation}", null);
        }
        $this->sidecar->respondToRpc(self::START, ['instance_id' => 'a']);
        $this->sidecar->respondToRpc(self::RERUN, ['newInstanceID' => 'b']);
    }

    public function testEveryOperationNamesTheAppThatOwnsTheWorkflow(): void
    {
        $orders = $this->workflows->forApp('orders');
        $orders->schedule('Checkout', instanceId: 'a');
        $orders->raiseEvent('a', 'paid');
        $orders->suspend('a');
        $orders->resume('a');
        $orders->waitForStart('a');
        $orders->waitForCompletion('a');
        $orders->terminate('a');
        $orders->purge('a');

        self::assertSame(
            [['instanceID' => 'a', 'appID' => 'orders'], ...array_fill(0, 7, ['appID' => 'orders'])],
            array_map(static fn(RecordedRequest $request): array => $request->query, $this->sidecar->requests),
        );
        self::assertSame('b', $orders->rerun('a', 1));
        self::assertSame(['targetAppID' => 'orders'], $this->sidecar->rpcs[0]['request']['router'] ?? null);

        $this->workflows->terminate('a');
        self::assertSame([], array_last($this->sidecar->requests)?->query, 'The handler of the own app stays as it is');
    }

    public function testListingAndHistoryDoNotSilentlyAnswerForTheOwnApp(): void
    {
        $orders = $this->workflows->forApp('orders');
        foreach ([$orders->listInstanceIds(...), static fn() => $orders->getHistory('a')] as $operation) {
            try {
                $operation();
                self::fail('Dapr has no such operation');
            } catch (LogicException $refusal) {
                self::assertStringContainsString('only to the app that owns the workflows', $refusal->getMessage());
            }
        }
    }

    public function testAnEmptyAppIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->workflows->forApp('');
    }

    #[TestWith(['..', '2027-01-01'])]
    #[TestWith(['Checkout', '+10000-01-01'])]
    public function testAStartThatDaprCannotKeepIsRejected(string $name, string $startAt): void
    {
        try {
            $this->workflows->schedule($name, startAt: new \DateTimeImmutable($startAt));
            self::fail('Expected a rejection');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->sidecar->rpcs);
        }
    }

    public function testAWorkflowStartsLater(): void
    {
        $id = $this->workflows->forApp('orders')->schedule(
            'Checkout',
            ['item' => 'book'],
            instanceId: 'order-1',
            startAt: new \DateTime('2027-01-01T02:30:00.250+02:00'),
        );

        self::assertSame('a', $id);
        self::assertSame([], $this->sidecar->requests, 'the HTTP API cannot say when');
        $message = $this->sidecar->rpcs[0]['request'];
        self::assertSame(['dapr.workflow.start_time' => '2027-01-01T00:30:00.250000Z'], $message['options'] ?? null);
        self::assertSame(['order-1', 'Checkout', '{"item":"book"}', 'orders'], [$message['instance_id'] ?? null, $message['workflow_name'] ?? null, $message['input'] ?? null, $message['app_id'] ?? null]);
    }
}
