<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Fiber;
use PHPUnit\Framework\TestCase;

final class ContextTest extends TestCase
{
    public function testRunCarriesTheCapturedTokenIntoAFiberTheSdkDidNotCreate(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['request-1']);
        $context = Concurrent::capture();

        $fiber = new Fiber(static fn(): array => $context->run(static fn(): array => $tokens->getToken()));
        $fiber->start();

        self::assertSame(['request-1'], $fiber->getReturn());
    }

    public function testWithoutRunAForeignFiberHasNoToken(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['request-1']);

        $fiber = new Fiber(static fn(): array => $tokens->getToken());
        $fiber->start();

        self::assertSame([], $fiber->getReturn());
    }

    public function testRunRestoresWhatTheFiberHadBeforeEvenWhenTheClosureThrows(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['captured']);
        $context = Concurrent::capture();

        $fiber = new Fiber(static function () use ($tokens, $context): array {
            $tokens->setToken(['mine']);
            try {
                $context->run(static function (): never {
                    throw new \RuntimeException('boom');
                });
            } catch (\RuntimeException) {
            }
            return $tokens->getToken();
        });
        $fiber->start();

        self::assertSame(['mine'], $fiber->getReturn());
    }

    public function testRunReturnsTheClosureResult(): void
    {
        self::assertSame(42, Concurrent::capture()->run(static fn(): int => 42));
    }
}
