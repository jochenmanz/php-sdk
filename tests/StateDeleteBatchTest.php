<?php

declare(strict_types=1);

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\Mocks\VirtualSidecar;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * `StateHandler::delete()` sends its keys in parallel. The batch must act as one unit: when its task is cancelled, or
 * one member fails, no other member is left running.
 */
final class StateDeleteBatchTest extends TestCase implements Ticker
{
    /** @var array<string, Promise> the DELETE requests the server has received and not answered, by key */
    private array $open = [];
    /** @var list<string> */
    private array $cancelled = [];
    /** @var list<string> keys the server answers 409 on the next tick */
    private array $conflicting = [];
    /** @var list<string> every key the server received a DELETE for */
    private array $received = [];

    #[\Override]
    public function tick(): void
    {
        foreach ($this->conflicting as $key) {
            $this->open[$key]->resolve(new Response(409, [], '{"errorCode":"ERR_STATE_CONFLICT","message":"etag"}'));
            unset($this->open[$key]);
        }
        $this->conflicting = [];
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->open);
    }

    public function testCancellingTheGroupCancelsEveryPendingDelete(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        Scheduler::get()->attach($this);
        $state = $this->state();

        try {
            Concurrent::all(
                static fn(): mixed => new StateHandler($sidecar)->get('s', 'bad'),
                static fn() => $state->delete('s', 'a', 'b'),
            );
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }

        self::assertEqualsCanonicalizing(['a', 'b'], $this->cancelled);
    }

    public function testAFailingMemberCancelsTheOthers(): void
    {
        Scheduler::get()->attach($this);
        $state = $this->state();
        $this->conflicting = ['b'];

        try {
            Concurrent::all(static fn() => $state->delete('s', 'a', new DeleteTransactionRequest('b', 'stale')));
            self::fail('the conflict must be rethrown');
        } catch (EtagConflict) {
        }

        self::assertSame(['a'], $this->cancelled);
    }

    public function testAnInvalidEtagOnALaterMemberSendsNothing(): void
    {
        try {
            $this->state()->delete('s', 'a', new DeleteTransactionRequest('b', "bad\r\nvalue"));
            self::fail('the invalid ETag must be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->received, 'the first delete was never dispatched');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'empty key' => [''];
        yield 'dot key' => ['.'];
        yield 'parent segment key' => ['..'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidKeys')]
    public function testAnInvalidKeyOnALaterMemberSendsNothing(string $badKey): void
    {
        try {
            $this->state()->delete('s', 'a', $badKey);
            self::fail('the invalid key must be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->received, 'the first delete was never dispatched');
    }

    private function state(): StateHandler
    {
        $handler = function (RequestInterface $request): PromiseInterface {
            $key = rawurldecode(basename($request->getUri()->getPath()));
            $this->received[] = $key;
            $promise = new Promise(null, function () use ($key): void {
                $this->cancelled[] = $key;
                unset($this->open[$key]);
            });
            $this->open[$key] = $promise;

            return $promise;
        };

        return new StateHandler(new GuzzleTransport(new Client([
            'handler' => HandlerStack::create($handler),
            GuzzleTransport::POLLED_OPTION => true,
        ])));
    }
}
