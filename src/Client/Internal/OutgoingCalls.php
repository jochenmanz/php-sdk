<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Closure;
use Dapr\Exceptions\DaprException;

/**
 * The actor calls that one actor call makes, and whether they told it that a nested call has undone its changes.
 *
 * Any of them may have led to the nested call. The sidecar does not say which one, so all that come into question must fail.
 *
 * @internal
 */
final class OutgoingCalls
{
    private const int UNKNOWN = 0;

    private int $lastCall = self::UNKNOWN;

    /** @var array<int, true> by number of the call */
    private array $open = [];

    /** @var array<int, true> calls that may have led to a failed nested call, and have not reported a failure since */
    private array $suspects = [];

    /**
     * @template T
     *
     * @param Closure(): T $send returns the answer to one call
     *
     * @return T
     */
    public function track(Closure $send): mixed
    {
        $call = ++$this->lastCall;
        $this->open[$call] = true;
        try {
            return $send();
        } catch (DaprException $failure) {
            // Without an answer, for example after a timeout, the caller has only stopped waiting.
            if ($failure->getStatusCode() !== null) {
                unset($this->suspects[$call]);
            }

            throw $failure;
        } finally {
            unset($this->open[$call]);
        }
    }

    /** @return list<int> */
    public function open(): array
    {
        return array_keys($this->open);
    }

    /**
     * A nested call has failed, and the changes are undone. A call that has ended before cannot have told of it.
     *
     * @param list<int> $suspects calls that were open when the nested one began
     */
    public function mustReportFailure(array $suspects): void
    {
        foreach ($suspects === [] ? [self::UNKNOWN] : $suspects as $call) {
            $this->suspects[array_key_exists($call, $this->open) ? $call : self::UNKNOWN] = true;
        }
    }

    /** False when a nested call has failed, and it is not certain that the caller learned of it. */
    public function reportedEveryFailure(): bool
    {
        return $this->suspects === [];
    }
}
