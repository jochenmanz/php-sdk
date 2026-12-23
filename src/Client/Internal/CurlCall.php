<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Promise\Promise;
use Psr\Http\Message\ResponseInterface;

/**
 * A call that {@see CurlCalls} has in flight, with all its attempts.
 *
 * @internal
 */
final class CurlCall
{
    /** @var Promise<ResponseInterface, mixed> */
    public readonly Promise $answer;

    /** The attempt in flight, or `null` between two attempts. */
    public ?CurlAttempt $attempt = null;
    public int $attempts = 0;

    /** Whether the sidecar may have received an attempt that has failed. */
    public bool $maybeSent = false;

    /**
     * @param bool $forwarded whether a redirect is the answer of an invoked app
     * @param int $started from `hrtime(true)`
     * @param \Closure(self): void $wait blocks until the call has ended
     * @param \Closure(self): void $cancel
     */
    public function __construct(
        public readonly CurlRequest $request,
        public readonly bool $forwarded,
        public readonly int $started,
        \Closure $wait,
        \Closure $cancel,
    ) {
        $this->answer = new Promise(fn() => $wait($this), fn() => $cancel($this));
    }
}
