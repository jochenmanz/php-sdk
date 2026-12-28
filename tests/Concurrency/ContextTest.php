<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Fiber;
use PHPUnit\Framework\TestCase;

/** Without the reentrancy token of its caller, an actor call waits for the turn that it is part of. */
final class ContextTest extends TestCase
{
    public function testTasksInheritTheTokenAndKeepTheirOwnToThemselves(): void
    {
        $tokens = new ReentrancyTokenContext();
        $read = $tokens->getToken(...);
        $fiber = new Fiber(static function () use ($tokens, $read): array {
            $tokens->setToken(['caller']);
            $own = static function () use ($tokens, $read): array {
                $tokens->setToken(['own']);

                return $read();
            };

            return [...Concurrent::all($read, $own, static fn(): array => Concurrent::all($read)), $read()];
        });
        $fiber->start();

        self::assertSame([['caller'], ['own'], [['caller']], ['caller']], $fiber->getReturn());
        self::assertSame([], $read());
    }

    public function testABoundClosureCarriesTheTokenIntoAForeignFiberOnlyWhileItRuns(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['captured']);
        $others = new ReentrancyTokenContext(); // stands for the other things that a task inherits, such as the trace
        $seen = [];
        $work = Concurrent::bind(static function () use ($tokens, &$seen): never {
            $seen[] = $tokens->getToken();
            throw new \RuntimeException('boom');
        });

        new Fiber(static function () use ($tokens, $others, $work, &$seen): void {
            $seen[] = $tokens->getToken();
            $tokens->setToken(['mine']);
            $others->setToken(['also mine']);
            try {
                $work();
            } catch (\RuntimeException) {
            }
            array_push($seen, $tokens->getToken(), $others->getToken());
        })->start();

        self::assertSame([[], ['captured'], ['mine'], ['also mine']], $seen);
    }
}
