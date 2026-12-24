<?php

declare(strict_types=1);

namespace Dapr\Tests\Tracing;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Client\Handlers\HandlerSuspensionTest;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\VirtualSidecar;
use Dapr\Tracing\Internal\UnknownFiber;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Registry;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TraceFlags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Calls to the sidecar belong to the trace of the work that makes them.
 */
class TracePropagationTest extends TestCase
{
    private const string PARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private FakeSidecar $sidecar;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_TRACEPARENT'], $_SERVER['HTTP_TRACESTATE']);
    }

    public function testACallbackHandsItsTraceOnToEveryCall(): void
    {
        $this->serve(self::PARENT, function (): void {
            Concurrent::all($this->publish(...), $this->publish(...));
            $this->publish();
        });

        $headers = ['traceparent' => self::PARENT, 'tracestate' => 'vendor=1'];
        self::assertSame([$headers, $headers, $headers], $this->sentTraces());
    }

    public function testTheTraceEndsWithTheCallback(): void
    {
        $this->serve(self::PARENT, static fn(): null => null);
        $this->publish();
        $this->serve(null, $this->publish(...));

        self::assertSame([[], []], $this->sentTraces());
    }

    public function testAControllerOfAFrameworkUsesTheTraceOfItsRequest(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::PARENT;
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=1';
        $this->publish();

        self::assertSame([['traceparent' => self::PARENT, 'tracestate' => 'vendor=1']], $this->sentTraces());
    }

    public function testAnActivityContinuesTheTraceOfItsWorkflow(): void
    {
        $codec = new Codec();
        new LocalExecutor(new Registry()->activity('A', $this->publish(...)), new NullLogger())->execute($codec->encode(
            'WorkItem',
            ['activityRequest' => ['name' => 'A', 'parentTraceContext' => [
                'traceParent' => self::PARENT,
                'traceState' => ['value' => 'vendor=1'],
            ]]],
        ));

        self::assertSame([['traceparent' => self::PARENT, 'tracestate' => 'vendor=1']], $this->sentTraces());
    }

    public function testACallOverGrpcCarriesTheTrace(): void
    {
        $listener = new GrpcListener();
        $rpc = new GrpcTransport(new SidecarConfig(grpcEndpoint: "localhost:{$listener->port}", apiToken: 'secret'));
        $this->serve(self::PARENT, static fn() => Concurrent::all(static fn(): array => $rpc->call('TaskHubSidecarService/Hello', [])));

        [$sent] = array_values($listener->connections[0]->headers);
        self::assertSame([self::PARENT, 'secret'], [$sent['traceparent'] ?? null, $sent['dapr-api-token'] ?? null]);
    }

    public function testAnOwnTraceOfTheCallerWins(): void
    {
        $this->sidecar->respondToInvoke('billing', 'total', 1);
        $own = str_replace('4bf9', 'aaaa', self::PARENT);
        $this->serve(self::PARENT, fn() => $this->sidecar->client()->invoke->invoke('billing', 'total', headers: ['TraceParent' => $own]));

        self::assertSame([['traceparent' => $own]], $this->sentTraces());
    }

    public function testOtherHeadersStayAsTheyAre(): void
    {
        $this->sidecar->respondToInvoke('billing', 'total', 1);
        $this->serve(self::PARENT, fn() => $this->sidecar->client()->invoke->invoke('billing', 'total', headers: ['A' => 'y']));

        self::assertSame('y', $this->sidecar->requests[0]->headers['a'] ?? null);
        self::assertSame(self::PARENT, $this->sentTraces()[0]['traceparent'] ?? null);
    }

    #[WithoutErrorHandler]
    public function testReadingTheSpanInATaskRaisesNoWarning(): void
    {
        set_error_handler(static fn(int $_, string $message): never => throw new \ErrorException($message));
        try {
            Concurrent::all($this->publish(...));
        } finally {
            restore_error_handler();
        }

        self::assertCount(1, $this->sentTraces());
    }

    public function testAnActiveSpanOfOpenTelemetryComesFirst(): void
    {
        $span = SpanContext::create(str_repeat('ab', 16), str_repeat('cd', 8), TraceFlags::SAMPLED);
        $scope = Span::wrap($span)->activate();
        try {
            $this->serve(self::PARENT, $this->publish(...));
            Concurrent::all($this->publish(...));
        } finally {
            $scope->detach();
        }
        $this->serve(self::PARENT, $this->publish(...));

        self::assertSame(
            [...array_fill(0, 2, '00-' . str_repeat('ab', 16) . '-' . str_repeat('cd', 8) . '-01'), self::PARENT],
            array_column($this->sentTraces(), 'traceparent'),
        );
    }

    public function testOtherErrorsStillReachTheHandlerOfTheApp(): void
    {
        $seen = [];
        set_error_handler(static function (int $_, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        $fiber = new UnknownFiber();
        trigger_error('something else', E_USER_DEPRECATED);
        trigger_error('Access to not initialized OpenTelemetry context in fiber', E_USER_WARNING);
        $fiber->stop();
        trigger_error('afterwards', E_USER_WARNING);
        restore_error_handler();

        self::assertSame(['something else', 'afterwards'], $seen);
        self::assertTrue($fiber->isDetected);
    }

    /**
     * As in Amp or ReactPHP, where every request has a fiber of its own.
     */
    public function testTasksInheritTheSpanOfTheFiberThatStartsThem(): void
    {
        $main = self::span('aa')->activate();
        try {
            new \Fiber(function (): void {
                $scope = @self::span('bb')->activate(); // OpenTelemetry warns about each new fiber
                try {
                    $this->publish();
                    Concurrent::all(fn(): array => Concurrent::all($this->publish(...)));
                    Concurrent::all(function (): void {
                        $scope = @self::span('cc')->activate();
                        Concurrent::all($this->publish(...));
                        $scope->detach();
                    });
                } finally {
                    $scope->detach();
                }
            })->start();
        } finally {
            $main->detach();
        }

        self::assertSame(['bb', 'bb', 'cc'], array_map(
            static fn(array $trace): string => substr($trace['traceparent'] ?? '', 3, 2),
            $this->sentTraces(),
        ));
    }

    public function testACapturedContextLeavesTheTraceOfItsRunnerAlone(): void
    {
        $scope = self::span('aa')->activate();
        Concurrent::capture()->run($this->publish(...));
        $scope->detach();
        $this->publish();

        self::assertSame([['traceparent'], []], array_map(array_keys(...), $this->sentTraces()));
    }

    private static function span(string $byte): SpanInterface
    {
        return Span::wrap(SpanContext::create(str_repeat($byte, 16), str_repeat($byte, 8), TraceFlags::SAMPLED));
    }

    public function testAMalformedTraceIsNotPassedOn(): void
    {
        $this->serve('evil', $this->publish(...));

        self::assertSame([[]], $this->sentTraces());
    }

    /**
     * @param Closure(VirtualSidecar): Closure $call
     */
    #[DataProviderExternal(HandlerSuspensionTest::class, 'calls')]
    #[DataProvider('blockingCalls')]
    public function testEveryOperationOfTheClientCarriesTheTrace(Closure $call): void
    {
        $transport = new VirtualSidecar();
        $_SERVER['HTTP_TRACEPARENT'] = self::PARENT;
        try {
            $call($transport)();
        } catch (DaprThrowable) { // @mago-expect lint:no-empty-catch-clause — only the request matters
        }

        self::assertNotSame([], $transport->headers);
        foreach ($transport->headers as $headers) {
            self::assertSame(self::PARENT, $headers['traceparent'] ?? null);
        }
    }

    /**
     * Calls that send a request without waiting for it in a task.
     *
     * @return iterable<string, array{Closure(VirtualSidecar): Closure}>
     */
    public static function blockingCalls(): iterable
    {
        yield 'state delete' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new StateHandler($sidecar)->delete('store', 'a', 'b'),
        ];
        yield 'binary store stream' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BinaryStoreHandler($sidecar)->getStream('files', 'a'),
        ];
        yield 'crypto stream' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new CryptoHandler($sidecar)->decryptStream('vault', 'key', Utils::streamFor('x')),
        ];
    }

    private function publish(): void
    {
        $this->sidecar->client()->pubsub->publish('pubsub', 'orders', ['id' => 1]);
    }

    private function serve(?string $traceParent, Closure $handler): void
    {
        $headers = $traceParent === null ? [] : ['traceparent' => $traceParent, 'tracestate' => 'vendor=1'];
        new DaprAppBuilder()
            ->daprClient($this->sidecar->client())
            ->invocation('work', static function () use ($handler): void {
                $handler();
            })
            ->build()
            ->handle(new ServerRequest('POST', '/work', $headers));
    }

    /**
     * @return list<array<string, string>>
     */
    private function sentTraces(): array
    {
        return array_map(
            static fn($request): array => array_intersect_key($request->headers, ['traceparent' => 1, 'tracestate' => 1]),
            $this->sidecar->requests,
        );
    }
}
