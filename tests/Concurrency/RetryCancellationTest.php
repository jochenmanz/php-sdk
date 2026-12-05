<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\IdempotentRetry;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Mocks\VirtualSidecar;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * A call cancelled while it backs off before a retry must not send that retry. The handler is a scripted wire: the
 * first attempt answers `503`, a retry waits out its `delay` option (3 ticks) before it is "sent".
 */
final class RetryCancellationTest extends TestCase implements Ticker
{
    private int $now = 0;
    /** @var list<int> the attempts that reached the server */
    private array $sent = [];
    private int $attempts = 0;
    /** @var array<int, array{due: int, promise: Promise, attempt: int}> */
    private array $backingOff = [];

    #[\Override]
    public function tick(): void
    {
        ++$this->now;
        foreach ($this->backingOff as $id => $retry) {
            if ($retry['due'] > $this->now) {
                continue;
            }
            unset($this->backingOff[$id]);
            $this->sent[] = $retry['attempt'];
            $retry['promise']->resolve(new Response(200, [], '{"key":"k"}'));
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->backingOff);
    }

    public function testACallCancelledDuringBackoffNeverSendsItsRetry(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 2], ['bad']);
        Scheduler::get()->attach($sidecar);
        Scheduler::get()->attach($this);
        $state = $this->state();

        try {
            Concurrent::all(
                static fn(): mixed => $state->get('s', 'k'),
                static fn(): mixed => new StateHandler($sidecar)->get('s', 'bad'),
            );
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }
        for ($tick = 0; $tick < 10; ++$tick) {
            $this->tick();
        }

        self::assertSame([1], $this->sent, 'only the first attempt was sent; the retry in backoff was cancelled');
        self::assertSame([], $this->backingOff);
    }

    public function testARetryStillHappensWhenNobodyCancels(): void
    {
        Scheduler::get()->attach($this);
        $state = $this->state();

        $item = Concurrent::all(static fn(): mixed => $state->get('s', 'k'))[0];

        self::assertSame(['key' => 'k'], $item->value);
        self::assertSame([1, 2], $this->sent);
    }

    public function testARetryThatCannotBeStartedRejectsTheCallInsteadOfHangingIt(): void
    {
        $state = $this->state(throwOnRetry: true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the retry cannot be started');
        $state->get('s', 'k');
    }

    public function testARetryThatCannotBeStartedRejectsTheCallInsideAGroupToo(): void
    {
        $state = $this->state(throwOnRetry: true);

        $this->expectException(\RuntimeException::class);
        Concurrent::all(static fn(): mixed => $state->get('s', 'k'));
    }

    private function state(bool $throwOnRetry = false): StateHandler
    {
        $handler = function (RequestInterface $request, array $options) use ($throwOnRetry): PromiseInterface {
            $attempt = ++$this->attempts;
            if ($attempt > 1 && $throwOnRetry) {
                throw new \RuntimeException('the retry cannot be started');
            }
            if ($attempt === 1) {
                $this->sent[] = 1;

                return Create::promiseFor(new Response(503, [], '{"errorCode":"ERR_UNAVAILABLE","message":"later"}'));
            }
            // Guzzle's handlers start a request only after its `delay` option (milliseconds) has passed
            $promise = new Promise(null, function () use ($attempt): void {
                foreach ($this->backingOff as $id => $retry) {
                    if ($retry['attempt'] === $attempt) {
                        unset($this->backingOff[$id]);
                    }
                }
            });
            $this->backingOff[$attempt] = ['due' => $this->now + 3, 'promise' => $promise, 'attempt' => $attempt];

            return $promise;
        };
        $stack = HandlerStack::create($handler);
        $stack->push(IdempotentRetry::middleware(2), 'dapr_retry');

        return new StateHandler(new GuzzleTransport(new Client([
            'handler' => $stack,
            'http_errors' => false,
            GuzzleTransport::POLLED_OPTION => true,
        ])));
    }
}
