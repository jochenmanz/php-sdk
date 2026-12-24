<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Fiber;
use PHPUnit\Framework\TestCase;

final class ContextTest extends TestCase
{
    public function testABoundClosureCarriesTheTokenIntoAFiberTheSdkDidNotCreate(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['request-1']);

        $fiber = new Fiber(Concurrent::bind(static fn(): array => $tokens->getToken()));
        $fiber->start();

        self::assertSame(['request-1'], $fiber->getReturn());
    }

    public function testWithoutItAForeignFiberHasNoToken(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['request-1']);

        $fiber = new Fiber(static fn(): array => $tokens->getToken());
        $fiber->start();

        self::assertSame([], $fiber->getReturn());
    }

    public function testABoundClosureRestoresWhatTheFiberHadBeforeEvenWhenTheClosureThrows(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['captured']);
        $work = Concurrent::bind(static function (): never {
            throw new \RuntimeException('boom');
        });

        $fiber = new Fiber(static function () use ($tokens, $work): array {
            $tokens->setToken(['mine']);
            try {
                $work();
            } catch (\RuntimeException) {
            }
            return $tokens->getToken();
        });
        $fiber->start();

        self::assertSame(['mine'], $fiber->getReturn());
    }
}
