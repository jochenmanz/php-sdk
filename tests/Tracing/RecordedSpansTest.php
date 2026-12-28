<?php

declare(strict_types=1);

namespace Dapr\Tests\Tracing;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\SidecarConfig;
use Dapr\Tracing\Internal\TracedCall;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Codec;
use Dapr\PubSub\Subscription;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\VirtualSidecar;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What an app that has set up OpenTelemetry finds in its traces.
 */
class RecordedSpansTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT = '00-' . self::TRACE . '-00f067aa0ba902b7-01';

    private FakeSidecar $sidecar;
    private InMemoryExporter $exporter;
    private TracerProvider $provider;
    private ScopeInterface $scope;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->exporter = new InMemoryExporter();
        $this->useOpenTelemetry();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->scope->detach();
    }

    public function testACallbackAndItsCallsAreOneTrace(): void
    {
        $this->serve($this->publish(...));

        [$call, $callback] = $this->spans();
        self::assertSame(['POST publish/pubsub', SpanKind::KIND_CLIENT], [$call->getName(), $call->getKind()]);
        self::assertSame(['POST /work', SpanKind::KIND_SERVER], [$callback->getName(), $callback->getKind()]);
        self::assertSame(['00f067aa0ba902b7', $callback->getSpanId()], [$callback->getParentSpanId(), $call->getParentSpanId()]);
        self::assertSame([self::TRACE, self::TRACE], [$callback->getTraceId(), $call->getTraceId()]);
        self::assertSame(
            ['http.request.method' => 'POST', 'url.path' => '/work', 'http.route' => '/work', 'http.response.status_code' => 200],
            $callback->getAttributes()->toArray(),
        );
        self::assertSame(['POST', '/v1.0/publish/pubsub/orders'], [$call->getAttributes()->get('http.request.method'), $call->getAttributes()->get('url.path')]);
        self::assertSame(204, $call->getAttributes()->get('http.response.status_code'));
        self::assertSame($call->getSpanId(), $this->sentParent(0));
    }

    public function testSpansOfTheAppBelongToTheCallback(): void
    {
        $this->serve(function (): void {
            $span = $this->provider->getTracer('app')->spanBuilder('price the order')->startSpan();
            $scope = $span->activate();
            $this->publish();
            $scope->detach();
            $span->end();
        });

        [$call, $own, $callback] = $this->spans();
        self::assertSame($callback->getSpanId(), $own->getParentSpanId());
        self::assertSame($own->getSpanId(), $call->getParentSpanId());
    }

    public function testASpanOfTheFrameworkForTheSameRequestIsTheParent(): void
    {
        $framework = $this->provider->getTracer('app')->spanBuilder('request')->startSpan();
        $scope = $framework->activate();
        $sameTrace = "00-{$framework->getContext()->getTraceId()}-00f067aa0ba902b7-01";
        $this->serve(static fn(): null => null, $sameTrace);
        $this->serve(static fn(): null => null); // from elsewhere, such as an event that a command receives
        $scope->detach();

        [$same, $other] = $this->spans();
        self::assertSame($framework->getContext()->getSpanId(), $same->getParentSpanId());
        self::assertSame([self::TRACE, '00f067aa0ba902b7'], [$other->getTraceId(), $other->getParentSpanId()]);
    }

    #[WithoutErrorHandler]
    public function testConcurrentCallsEachHaveASpanBelowTheCallback(): void
    {
        set_error_handler(static fn(int $_, string $message): never => throw new \ErrorException($message));
        try {
            $this->serve(fn() => Concurrent::all($this->publish(...), $this->publish(...)));
        } finally {
            restore_error_handler();
        }

        [$first, $second, $callback] = $this->spans();
        self::assertSame([$callback->getSpanId(), $callback->getSpanId()], [$first->getParentSpanId(), $second->getParentSpanId()]);
        self::assertNotSame($first->getSpanId(), $second->getSpanId());
    }

    public function testAFailedCallSaysWhy(): void
    {
        try {
            new StateHandler(new VirtualSidecar(failing: ['order-7']))->get('orders', 'order-7');
            self::fail('The call succeeded');
        } catch (DaprException) { // @mago-expect lint:no-empty-catch-clause — the span is the subject
        }

        [$call] = $this->spans();
        self::assertSame('GET state/orders', $call->getName());
        self::assertSame('/v1.0/state/orders/order-7', $call->getAttributes()->get('url.path'));
        self::assertSame(['500', 500], [$call->getAttributes()->get('error.type'), $call->getAttributes()->get('http.response.status_code')]);
        self::assertSame(StatusCode::STATUS_ERROR, $call->getStatus()->getCode());
    }

    public function testACancelledCallEndsItsSpan(): void
    {
        $transport = new VirtualSidecar(['slow' => 50, 'fast' => 1]);
        Scheduler::get()->attach($transport);
        $sidecar = new StateHandler($transport);
        Concurrent::race(static fn() => $sidecar->get('orders', 'slow'), static fn() => $sidecar->get('orders', 'fast'));

        $paths = array_map(static fn(SpanDataInterface $span): mixed => $span->getAttributes()->get('url.path'), $this->spans());
        sort($paths);
        self::assertSame(['/v1.0/state/orders/fast', '/v1.0/state/orders/slow'], $paths);
        foreach ($this->spans() as $span) {
            self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        }
        self::assertCount(1, array_filter($this->spans(), static fn(SpanDataInterface $span): bool => ($span->getEvents()[0] ?? null)?->getName() === 'cancelled'));
    }

    public function testASpanHoldsNothingThatAnotherAppHasAnswered(): void
    {
        $this->sidecar->respondToInvoke('billing', 'charge', new Response(400, [], '{"error":"card of ada declined"}'));
        try {
            $this->sidecar->client()->invoke->invoke('billing', 'charge');
            self::fail('The call succeeded');
        } catch (DaprException) { // @mago-expect lint:no-empty-catch-clause — the span is the subject
        }

        [$call] = $this->spans();
        self::assertSame('400', $call->getAttributes()->get('error.type'));
        self::assertStringNotContainsString('ada', serialize([$call->getStatus(), $call->getAttributes()->toArray(), $call->getEvents()]));
    }

    public function testACallbackThatFailsIsAnError(): void
    {
        $this->serve(static fn(): never => throw new \RuntimeException('broken'));

        self::assertSame(StatusCode::STATUS_ERROR, $this->spans()[0]->getStatus()->getCode());
        self::assertSame('500', $this->spans()[0]->getAttributes()->get('error.type'));
    }

    public function testACallThatCannotBeSentEndsItsSpanToo(): void
    {
        try {
            TracedCall::send(new CurlTransport(new SidecarConfig()), 'GET', '/v1.0/state/orders/a b');
            self::fail('Nothing was sent');
        } catch (\InvalidArgumentException) { // @mago-expect lint:no-empty-catch-clause — the span is the subject
        }

        self::assertSame(\InvalidArgumentException::class, $this->spans()[0]->getAttributes()->get('error.type'));
    }

    #[TestWith(['PUT', '/actors/Cart/ada/method/add', 'PUT /actors/{actorType}/{actorId}/method/{method}'])]
    #[TestWith(['POST', '/dapr/pubsub/pubsub/orders', 'POST /dapr/pubsub/pubsub/orders'])]
    #[TestWith(['GET', '/unknown/7', 'GET'])]
    public function testTheNameOfACallbackHoldsNoId(string $method, string $path, string $name): void
    {
        new DaprAppBuilder()
            ->logger(new NullLogger())
            ->topic(new Subscription('pubsub', 'orders'), static function (): void {})
            ->build()
            ->handle(new ServerRequest($method, $path));

        self::assertSame($name, $this->spans()[0]->getName());
    }

    public function testHealthChecksAndTheReplaysOfAWorkflowAreNotRecorded(): void
    {
        $turn = new Codec()->encode('WorkItem', ['workflowRequest' => ['instanceId' => 'order-7', 'newEvents' => []]]);
        $app = new DaprAppBuilder()->logger(new NullLogger())->workflows(new Registry(), 'secret')->build();

        foreach ([
            new ServerRequest('GET', '/healthz'),
            new ServerRequest('POST', HttpExecutor::PATH, [WorkItemSignature::HEADER => WorkItemSignature::of($turn, 'secret')], $turn),
        ] as $request) {
            self::assertSame(200, $app->handle($request)->getStatusCode());
        }

        self::assertSame([], $this->spans());
    }

    public function testAnActivityHasASpan(): void
    {
        new LocalExecutor(new Registry()->activity('charge', $this->publish(...)), new NullLogger())->execute(new Codec()->encode(
            'WorkItem',
            ['activityRequest' => [
                'name' => 'charge',
                'workflowInstance' => ['instanceId' => 'order-7'],
                'parentTraceContext' => ['traceParent' => self::PARENT],
            ]],
        ));

        [$call, $activity] = $this->spans();
        self::assertSame(['activity charge', self::TRACE], [$activity->getName(), $activity->getTraceId()]);
        self::assertSame('order-7', $activity->getAttributes()->get('dapr.workflow.instance_id'));
        self::assertSame($activity->getSpanId(), $call->getParentSpanId());
    }

    public function testACallOverGrpcHasASpan(): void
    {
        $listener = new GrpcListener();
        $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "localhost:{$listener->port}"));
        Concurrent::all(static fn(): array => $rpc->call('TaskHubSidecarService/Hello', []));

        [$call] = $this->spans();
        [$sent] = array_values($listener->connections[0]->headers);
        self::assertSame('TaskHubSidecarService/Hello', $call->getName());
        self::assertStringContainsString($call->getSpanId(), $sent['traceparent'] ?? '');
    }

    public function testACallThatSendsItsOwnTraceIsLeftAlone(): void
    {
        $this->sidecar->respondToInvoke('billing', 'total', 1);
        $this->sidecar->client()->invoke->invoke('billing', 'total', headers: ['TraceParent' => self::PARENT]);

        self::assertSame([], $this->spans());
    }

    public function testWhatTheAppDoesNotSampleIsPassedOnAsUnsampled(): void
    {
        $this->scope->detach();
        $this->useOpenTelemetry(new AlwaysOffSampler());
        $this->publish();

        self::assertSame([], $this->spans());
        $flags = explode('-', $this->sidecar->requests[0]->headers['traceparent'] ?? '')[3] ?? '';
        self::assertSame(0, hexdec($flags) & TraceFlags::SAMPLED);
    }

    private function useOpenTelemetry(?SamplerInterface $sampler = null): void
    {
        $this->provider = new TracerProvider(new SimpleSpanProcessor($this->exporter), $sampler);
        $this->scope = Configurator::create()->withTracerProvider($this->provider)->activate();
    }

    /**
     * @return list<SpanDataInterface> in the order in which they ended
     */
    private function spans(): array
    {
        return array_values($this->exporter->getSpans());
    }

    private function sentParent(int $request): string
    {
        return explode('-', $this->sidecar->requests[$request]->headers['traceparent'] ?? '--')[2];
    }

    private function publish(): void
    {
        $this->sidecar->client()->pubsub->publish('pubsub', 'orders', ['id' => 1]);
    }

    private function serve(Closure $handler, string $traceParent = self::PARENT): void
    {
        new DaprAppBuilder()
            ->logger(new NullLogger())
            ->daprClient($this->sidecar->client())
            ->invocation('work', static function () use ($handler): void {
                $handler();
            })
            ->build()
            ->handle(new ServerRequest('POST', '/work', ['traceparent' => $traceParent]));
    }
}
