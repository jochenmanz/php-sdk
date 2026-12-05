<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Client\BindingRequest;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A caller-supplied type: records which task's reentrancy token was current while it was built. */
final class TokenProbe
{
    public static ?ReentrancyTokenContext $tokens = null;
    /** @var list<string> */
    public static array $seen = [];

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        self::$seen[] = implode(',', self::$tokens?->getToken() ?? []);

        return new self();
    }
}

/**
 * Caller-supplied hydration (`fromArray()`, constructors) runs in the fiber of the task that made the call. The
 * scheduler drains promise callbacks from its own pump, so hydrating inside one would see the pump's reentrancy token.
 */
final class HydrationContextTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(VirtualSidecar): Closure}>
     */
    public static function calls(): iterable
    {
        yield 'binding' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BindingHandler($sidecar)->send(
                new BindingRequest('queue', 'get'),
                TokenProbe::class,
            ),
        ];
        yield 'invoke' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new InvokeHandler($sidecar)->invoke(
                'orders',
                'get',
                as: TokenProbe::class,
            ),
        ];
        yield 'actor invoke' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->invokeActorMethod(
                'POST',
                new ActorReference('id', 'Type'),
                'm',
                as: TokenProbe::class,
            ),
        ];
        yield 'actor get state' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->getActorState(
                new ActorReference('id', 'Type'),
                'key',
                TokenProbe::class,
            ),
        ];
        yield 'state get' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new StateHandler($sidecar)->get(
                'store',
                'key',
                TokenProbe::class,
            ),
        ];
    }

    /**
     * @param Closure(VirtualSidecar): Closure $call
     */
    #[DataProvider('calls')]
    public function testHydrationSeesTheTokenOfTheTaskThatCalled(Closure $call): void
    {
        $tokens = new ReentrancyTokenContext();
        TokenProbe::$tokens = $tokens;
        TokenProbe::$seen = [];
        $sidecar = new VirtualSidecar(defaultLatency: 2, answers: static fn(string $path): array => [
            200,
            '{"key":"value"}',
            ['Content-Type' => 'application/json'],
        ]);
        Scheduler::get()->attach($sidecar);
        $tokens->setToken(['pump-token']);
        $run = static fn(string $token): Closure => static function () use ($tokens, $call, $sidecar, $token): void {
            $tokens->setToken([$token]);
            $call($sidecar)();
        };

        try {
            Concurrent::all($run('task-1'), $run('task-2'));
        } finally {
            $tokens->clearToken();
            TokenProbe::$tokens = null;
        }

        sort(TokenProbe::$seen);
        self::assertSame(['task-1', 'task-2'], TokenProbe::$seen);
    }
}
