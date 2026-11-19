<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ReferenceScope;
use PHPUnit\Framework\TestCase;

/**
 * The reference that applies to code running now: the innermost of its own Fiber, never one that another Fiber set
 * while this one waited, and gone once the call that set it returned or threw.
 */
final class ReferenceScopeTest extends TestCase
{
    public function testTheInnermostCallDecidesAndTheEnclosingOneAppliesAgainAfterItReturns(): void
    {
        $scope = new ReferenceScope();
        $a = new ActorReference('1', 'A');
        $b = new ActorReference('1', 'B');

        $seen = $scope->run($a, static function () use ($scope, $b): array {
            $inner = $scope->run($b, static fn(): ?ActorReference => $scope->current());

            return [$inner, $scope->current()];
        });

        self::assertSame([$b, $a], $seen);
        self::assertNull($scope->current());
    }

    public function testACallThatThrowsLeavesTheEnclosingReferenceInPlace(): void
    {
        $scope = new ReferenceScope();
        $a = new ActorReference('1', 'A');

        $after = $scope->run($a, static function () use ($scope): ?ActorReference {
            try {
                $scope->run(new ActorReference('1', 'B'), static fn(): never => throw new RuntimeException('fails'));
            } catch (RuntimeException) {
            }

            return $scope->current();
        });

        self::assertSame($a, $after);
        self::assertNull($scope->current());
    }

    public function testAFiberThatResumesSeesItsOwnReferenceAndNotOneSetWhileItWaited(): void
    {
        $scope = new ReferenceScope();
        $a = new ActorReference('1', 'A');
        $b = new ActorReference('1', 'B');
        $waiting = static fn(ActorReference $reference): Fiber => new Fiber(static fn(): ?ActorReference => $scope->run(
            $reference,
            static function () use ($scope): ?ActorReference {
                Fiber::suspend();

                return $scope->current();
            },
        ));
        $first = $waiting($a);
        $second = $waiting($b);

        $first->start();
        $second->start();
        self::assertNull($scope->current(), 'code outside the Fibers has no reference');
        $first->resume();
        $second->resume();

        self::assertSame($a, $first->getReturn());
        self::assertSame($b, $second->getReturn());
        self::assertNull($scope->current());
    }
}
