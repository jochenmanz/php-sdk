<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;

/** @internal Joins several writes into one promise that succeeds only when all of them do. */
final class AllOrNone
{
    /**
     * Settles once all members finish, rejecting with the first failure after cancelling remaining pending members.
     * Cancelling the returned promise cancels all members (Guzzle's `Utils::all()` leaves them running).
     *
     * @param list<PromiseInterface<ResponseInterface>> $members
     *
     * @return PromiseInterface<null>
     */
    public static function settle(array $members): PromiseInterface
    {
        $aggregate = Utils::all($members);
        /** @var Promise<null, mixed> $result */
        $result = new Promise(static function () use ($aggregate): void {
            $aggregate->wait(false);
        }, static function () use ($members): void {
            self::cancelAll($members);
        });
        $aggregate->then(static fn(): mixed => $result->resolve(null), static function (mixed $failure) use (
            $members,
            $result,
        ): void {
            self::cancelAll($members);
            $result->reject($failure);
        });

        return $result;
    }

    /**
     * @param list<PromiseInterface<ResponseInterface>> $promises
     */
    public static function cancelAll(array $promises): void
    {
        foreach ($promises as $promise) {
            $promise->cancel();
        }
    }
}
