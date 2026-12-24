<?php

declare(strict_types=1);

namespace Dapr\Tests\Worker;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Worker\Internal\WorkScope;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * When work that overlaps gets fresh services.
 */
final class WorkScopeTest extends TestCase
{
    public function testWorkThatOverlapsAllTheTimeStillGetsFreshServices(): void
    {
        [$ended, $resetAfter] = [0, []];
        $scope = new WorkScope(static function () use (&$ended, &$resetAfter): void {
            $resetAfter[] = $ended;
        }, holdAfter: 0.02);
        $slot = static function (float $delay) use ($scope, &$ended): Closure {
            return static function () use ($scope, $delay, &$ended): void {
                Concurrent::delay($delay);
                for ($i = 0; $i < 20; $i++) {
                    $scope->run(static fn() => Concurrent::delay(0.01));
                    $ended++;
                }
            };
        };

        Concurrent::all($slot(0.0), $slot(0.005));

        self::assertLessThan(30, $resetAfter[0], 'The first reset must not wait for the end of the load');
    }

    public function testNewWorkThatRunningWorkWaitsForIsHeldBackOnlyForAWhile(): void
    {
        $scope = new WorkScope(static fn(): null => null, holdAfter: 0.0, holdFor: 0.02);
        $isDone = false;
        Concurrent::all(
            static fn() => $scope->run(static function () use (&$isDone): void {
                for ($i = 0; $i < 200 && !$isDone; $i++) {
                    Concurrent::delay(0.005);
                }
            }),
            static function () use ($scope, &$isDone): void {
                $scope->run(static fn(): null => null);
                Concurrent::delay(0.001);
                $scope->run(static function () use (&$isDone): void {
                    $isDone = true;
                });
            },
        );

        self::assertTrue($isDone);
    }

    /** Symfony's cache pools save what is deferred while they are reset, which is a call to the sidecar. */
    public function testWorkDoesNotBeginInTheMiddleOfAReset(): void
    {
        $customer = null;
        $scope = new WorkScope(static function () use (&$customer): void {
            Concurrent::delay(0.02);
            $customer = null;
        });
        $serve = static fn(string $name): ?string => $scope->run(static function () use ($name, &$customer): ?string {
            $customer = $name;
            Concurrent::delay(0.03);

            return $customer;
        });

        [, $second] = Concurrent::all(static fn(): ?string => $serve('a'), static function () use ($serve): ?string {
            Concurrent::delay(0.04);

            return $serve('b');
        });

        self::assertSame('b', $second);
    }

    public function testAFailedResetDoesNotFailTheWork(): void
    {
        $scope = new WorkScope(static fn() => throw new RuntimeException('no database'));

        self::assertSame(['done', 'done'], [$scope->run(static fn(): string => 'done'), $scope->run(static fn(): string => 'done')]);
    }
}
