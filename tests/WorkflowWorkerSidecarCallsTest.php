<?php

declare(strict_types=1);

use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\GrpcException;
use Dapr\Mocks\ScriptedSidecarClient;
use Dapr\Mocks\ScriptedWorkItemStream;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\InvalidSidecarMessageException;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\TaskHubGrpcWorker;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The worker's own sidecar calls, run through `start()` against a scripted stub: the metadata each call carries and
 * how the status each call ends with reaches the caller.
 */
final class WorkflowWorkerSidecarCallsTest extends TestCase
{
    private const string TOKEN = 'synthetic-test-token';

    public function testConfiguredTokenAuthenticatesEveryWorkerCall(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $sidecar->streams = [new ScriptedWorkItemStream([self::workflowItem(), self::activityItem()], self::ok())];

        $worker->start(self::registry());

        self::assertSame(
            ['Hello', 'GetWorkItems', 'CompleteWorkflowTask', 'CompleteActivityTask', 'Hello', 'GetWorkItems'],
            $sidecar->methods(),
        );
        foreach ($sidecar->calls as [$method, $metadata]) {
            self::assertSame(['dapr-api-token' => [self::TOKEN]], $metadata, $method);
        }
        self::assertCount(1, $sidecar->activityResponses);
        self::assertSame(self::activityItem()->getCompletionToken(), $sidecar->activityResponses[0]->getCompletionToken());
        self::assertSame('"receipt-1"', $sidecar->activityResponses[0]->getResult()->getValue());
        self::assertNull($sidecar->activityResponses[0]->getFailureDetails());
    }

    public function testWorkerWithoutATokenSendsNoTokenMetadata(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar);
        $sidecar->streams = [new ScriptedWorkItemStream([self::workflowItem(), self::activityItem()], self::ok())];

        $worker->start(self::registry());

        self::assertCount(6, $sidecar->calls);
        foreach ($sidecar->calls as [$method, $metadata]) {
            self::assertSame([], $metadata, $method);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function rejections(): iterable
    {
        yield 'unauthenticated' => [16];
        yield 'permission denied' => [7];
    }

    #[DataProvider('rejections')]
    public function testRejectedHelloSurfacesTheOriginalStatusAndTrailers(int $code): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $sidecar->helloStatuses = [ScriptedSidecarClient::status($code, 'Unauthorized', [
            'www-authenticate' => ['dapr-api-token'],
        ])];

        $error = self::failureOf($worker);

        self::assertInstanceOf(GrpcException::class, $error);
        self::assertSame($code, $error->grpcStatus);
        self::assertSame('Unauthorized', $error->details);
        self::assertSame(['www-authenticate' => ['dapr-api-token']], $error->metadata);
        self::assertSame(['Hello'], $sidecar->methods());
        self::assertSame([], $worker->delays);
    }

    public function testRejectedCompletionSurfacesWithoutASecondCompletion(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $sidecar->streams = [new ScriptedWorkItemStream([self::activityItem()], self::ok())];
        $sidecar->completionStatuses = [ScriptedSidecarClient::status(16, 'Unauthorized')];

        $error = self::failureOf($worker);

        self::assertInstanceOf(GrpcException::class, $error);
        self::assertSame(16, $error->grpcStatus);
        self::assertSame(['Hello', 'GetWorkItems', 'CompleteActivityTask'], $sidecar->methods());
        self::assertSame([], $worker->delays);
    }

    public function testTransientCompletionFailureReconnectsWithoutResubmitting(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $sidecar->streams = [new ScriptedWorkItemStream([self::workflowItem()], self::ok())];
        $sidecar->completionStatuses = [ScriptedSidecarClient::status(14, 'connection reset')];

        $worker->start(self::registry());

        // The sidecar redelivers an unacknowledged work item; the worker never answers it twice on its own.
        self::assertSame(
            ['Hello', 'GetWorkItems', 'CompleteWorkflowTask', 'Hello', 'GetWorkItems'],
            $sidecar->methods(),
        );
        self::assertSame([1], $worker->delays);
    }

    public function testAnIdleHealthPingLetsTheWorkerObserveStop(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $items = static function () use ($worker): \Generator {
            $worker->stop();
            yield (new Proto\WorkItem())->setHealthPing(new Proto\HealthPing());
            self::fail('The worker should stop reading after the health ping.');
        };
        $stream = new ScriptedWorkItemStream($items(), ScriptedSidecarClient::status(1, 'cancelled'));
        $sidecar->streams = [$stream];

        $worker->start(self::registry());

        self::assertTrue($stream->cancelled);
        self::assertSame(['Hello', 'GetWorkItems'], $sidecar->methods());
        self::assertSame([], $worker->delays);
    }

    public function testStreamEndingWithATransientStatusKeepsItsTrailersAndReconnects(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN);
        $sidecar->streams = [new ScriptedWorkItemStream([], ScriptedSidecarClient::status(14, 'sidecar restarting', [
            'retry-after' => ['1'],
        ]))];

        $worker->start(self::registry());

        self::assertSame([1], $worker->delays);
        self::assertCount(1, $worker->failures);
        self::assertInstanceOf(GrpcException::class, $worker->failures[0]);
        self::assertSame(14, $worker->failures[0]->grpcStatus);
        self::assertSame(['retry-after' => ['1']], $worker->failures[0]->metadata);
    }

    /** @return iterable<string, array{\stdClass}> */
    public static function statusesWithoutACode(): iterable
    {
        yield 'no code' => [(object) ['details' => 'no code']];
        yield 'code as text' => [(object) ['code' => '0', 'details' => '']];
    }

    #[DataProvider('statusesWithoutACode')]
    public function testHelloStatusWithoutAnIntegerCodeIsAFailure(\stdClass $status): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar);
        $sidecar->helloStatuses = array_fill(0, 5, $status);

        $error = self::failureOf($worker);

        self::assertInstanceOf(GrpcException::class, $error);
        self::assertSame(2, $error->grpcStatus);
        self::assertNotContains('GetWorkItems', $sidecar->methods());
    }

    public function testStreamStatusWithoutACodeIsAFailure(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar);
        $sidecar->streams = [new ScriptedWorkItemStream([], (object) [])];

        $worker->start(self::registry());

        self::assertCount(1, $worker->failures);
        self::assertInstanceOf(GrpcException::class, $worker->failures[0]);
        self::assertSame(2, $worker->failures[0]->grpcStatus);
    }

    public function testStatusThatIsNotAStatusRecordIsAProtocolError(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new SidecarCallWorker($sidecar);
        $sidecar->helloStatuses = array_fill(0, 5, null);

        $error = self::failureOf($worker);

        self::assertInstanceOf(InvalidSidecarMessageException::class, $error);
        self::assertInstanceOf(DaprThrowable::class, $error);
        self::assertInstanceOf(UnexpectedValueException::class, $error);
        self::assertSame('Hello returned no gRPC status.', $error->getMessage());
    }

    /**
     * Subclasses written before the token existed may set the protected logger and client in their own constructor
     * without calling the parent's; their sidecar calls must still work, unauthenticated.
     */
    public function testSubclassThatSkipsTheParentConstructorCanStillCallTheSidecar(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $worker = new LegacyConstructorWorker($sidecar);

        $worker->callHello();
        $worker->callSendWorkflowResponse(new Proto\WorkflowResponse()->setInstanceId('wf-1'));
        $worker->callSendActivityResponse(new Proto\ActivityResponse()->setInstanceId('wf-1'));

        self::assertSame(['Hello', 'CompleteWorkflowTask', 'CompleteActivityTask'], $sidecar->methods());
        foreach ($sidecar->calls as [$method, $metadata]) {
            self::assertSame([], $metadata, $method);
        }
    }

    public function testTokenStaysOutOfLogsAndFailures(): void
    {
        $sidecar = ScriptedSidecarClient::create();
        $logs = new RecordingWorkerLog();
        $worker = new SidecarCallWorker($sidecar, apiToken: self::TOKEN, logger: $logs);
        $sidecar->helloStatuses = [ScriptedSidecarClient::status(16, 'Unauthorized')];

        $error = self::failureOf($worker);

        self::assertNotSame([], $logs->records);
        self::assertStringNotContainsString(self::TOKEN, json_encode($logs->records, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::TOKEN, (string) $error);
    }

    private static function failureOf(TaskHubGrpcWorker $worker): Throwable
    {
        try {
            $worker->start(self::registry());
        } catch (Throwable $error) {
            return $error;
        }

        self::fail('The worker must fail.');
    }

    private static function ok(): stdClass
    {
        return ScriptedSidecarClient::status(0);
    }

    private static function registry(): Registry
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator(
            'Checkout',
            static fn(WorkflowContext $ctx, mixed $input): Generator => yield $ctx->callActivity('Charge', $input),
        );
        $registry->addNamedActivity('Charge', static fn(ActivityContext $ctx, mixed $input): string => 'receipt-1');

        return $registry;
    }

    private static function workflowItem(): Proto\WorkItem
    {
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('wf-1')
            ->setNewEvents([
                new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Checkout')),
            ]);

        return new Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('completion-1');
    }

    private static function activityItem(): Proto\WorkItem
    {
        return new Proto\WorkItem()
            ->setActivityRequest(
                new Proto\ActivityRequest()
                    ->setName('Charge')
                    ->setTaskId(0)
                    ->setWorkflowInstance(new Proto\WorkflowInstance()->setInstanceId('wf-1')),
            )
            ->setCompletionToken('completion-2');
    }
}

/**
 * The real worker on a scripted stub. It stops once the scripted streams run out and records the reconnect delays it
 * asked for and the failures it logged, without sleeping.
 */
final class SidecarCallWorker extends TaskHubGrpcWorker
{
    /** @var list<int> */
    public array $delays = [];

    /** @var list<Throwable> */
    public array $failures = [];

    public function __construct(
        private readonly ScriptedSidecarClient $sidecar,
        ?string $apiToken = null,
        ?Psr\Log\LoggerInterface $logger = null,
    ) {
        parent::__construct(logger: $logger, apiToken: $apiToken);
        $sidecar->whenStreamsRunOut = $this->stop(...);
    }

    #[\Override]
    protected function initializeClient(): void
    {
        $this->client = $this->sidecar;
    }

    #[\Override]
    protected function retryDelayMs(int $retryCount): int
    {
        $this->delays[] = $retryCount;

        return 0;
    }

    #[\Override]
    protected function hello(): void
    {
        try {
            parent::hello();
        } catch (Throwable $failure) {
            $this->failures[] = $failure;
            throw $failure;
        }
    }

    #[\Override]
    protected function getWorkItems(Registry $registry): void
    {
        try {
            parent::getWorkItems($registry);
        } catch (Throwable $failure) {
            $this->failures[] = $failure;
            throw $failure;
        }
    }
}

/**
 * A subclass in the style that predates the token: it supplies the protected logger and client itself and never calls
 * the parent constructor.
 */
final class LegacyConstructorWorker extends TaskHubGrpcWorker
{
    public function __construct(ScriptedSidecarClient $sidecar)
    {
        $this->logger = new Psr\Log\NullLogger();
        $this->client = $sidecar;
    }

    public function callHello(): void
    {
        $this->hello();
    }

    public function callSendWorkflowResponse(Proto\WorkflowResponse $response): void
    {
        $this->sendWorkflowResponse($response);
    }

    public function callSendActivityResponse(Proto\ActivityResponse $response): void
    {
        $this->sendActivityResponse($response);
    }
}

final class RecordingWorkerLog extends Psr\Log\AbstractLogger
{
    /** @var list<array{mixed, string, array<mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
