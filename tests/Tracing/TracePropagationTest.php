<?php

declare(strict_types=1);

namespace Dapr\Tests\Tracing;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Client\Handlers\HandlerSuspensionTest;
use Dapr\Tests\Mocks\VirtualSidecar;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Registry;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProviderExternal;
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
        unset($_SERVER['HTTP_TRACEPARENT']);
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
        $this->publish();

        self::assertSame([['traceparent' => self::PARENT]], $this->sentTraces());
    }

    public function testAnActivityContinuesTheTraceOfItsWorkflow(): void
    {
        $codec = new Codec();
        new LocalExecutor(new Registry()->activity('A', $this->publish(...)), new NullLogger())->execute($codec->encode(
            'WorkItem',
            ['activityRequest' => ['name' => 'A', 'parentTraceContext' => ['traceParent' => self::PARENT]]],
        ));

        self::assertSame([['traceparent' => self::PARENT]], $this->sentTraces());
    }

    public function testAnOwnTraceOfTheCallerWins(): void
    {
        $this->sidecar->respondToInvoke('billing', 'total', 1);
        $own = str_replace('4bf9', 'aaaa', self::PARENT);
        $this->serve(self::PARENT, fn() => $this->sidecar->client()->invoke->invoke('billing', 'total', headers: ['TraceParent' => $own]));

        self::assertSame([['traceparent' => $own]], $this->sentTraces());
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
