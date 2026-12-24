<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Closure;
use Dapr\Client\Internal\Transport\PollableTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\Tests\Mocks\VirtualSidecar;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class StateDeleteBatchTest extends TestCase implements Ticker
{
    /** @var array<string, Promise> */
    private array $open = [];
    /** @var list<string> */
    private array $cancelled = [];
    /** @var list<string> */
    private array $conflicting = [];
    /** @var list<string> */
    private array $received = [];

    #[\Override]
    public function tick(): void
    {
        foreach ($this->conflicting as $key) {
            $this->open[$key]->reject(DaprException::fromResponse(
                new Response(409, [], '{"errorCode":"ERR_STATE_CONFLICT","message":"etag"}'),
            ));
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
            self::fail('Failure must be rethrown');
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
            self::fail('Conflict must be rethrown');
        } catch (EtagConflict) {
        }

        self::assertSame(['a'], $this->cancelled);
    }

    public function testAnInvalidEtagOnALaterMemberSendsNothing(): void
    {
        try {
            $this->state()->delete('s', 'a', new DeleteTransactionRequest('b', "bad\r\nvalue"));
            self::fail('Invalid ETag must be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->received, 'First delete must not be dispatched');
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
            self::fail('Invalid key must be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->received, 'First delete must not be dispatched');
    }

    private function state(): StateHandler
    {
        $delete = function (string $path): PromiseInterface {
            $key = rawurldecode(basename($path));
            $this->received[] = $key;
            $promise = new Promise(null, function () use ($key): void {
                $this->cancelled[] = $key;
                unset($this->open[$key]);
            });
            $this->open[$key] = $promise;

            return $promise;
        };

        return new StateHandler(new class($delete) implements PollableTransport {
            public function __construct(
                private readonly Closure $delete,
            ) {}

            #[\Override]
            public function isPolled(): bool
            {
                return true;
            }

            #[\Override]
            public function request(string $method, string $path, array $options = []): PromiseInterface
            {
                return ($this->delete)($path);
            }
        });
    }
}
