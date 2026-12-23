<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\DaprException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Promise;
use Psr\Http\Message\ResponseInterface;

/**
 * A call that {@see DirectCalls} has in flight, with all its attempts.
 *
 * @internal
 */
final class DirectCall
{
    /** @var Promise<ResponseInterface, mixed> */
    public readonly Promise $answer;

    /** The attempt in flight, or `null` between two attempts. */
    public ?DirectAttempt $attempt = null;
    public int $attempts = 0;

    /** Whether the sidecar may have received any attempt. */
    public bool $maybeSent = false;

    /**
     * @param bool $forwarded whether a redirect is the answer of an invoked app
     * @param int $started from `hrtime(true)`
     * @param \Closure(self): void $wait blocks until the call has ended
     * @param \Closure(self): void $cancel
     */
    public function __construct(
        public readonly DirectRequest $request,
        public readonly bool $forwarded,
        public readonly int $started,
        \Closure $wait,
        \Closure $cancel,
    ) {
        $this->answer = new Promise(fn() => $wait($this), fn() => $cancel($this));
    }

    /**
     * @throws \Dapr\Exceptions\DaprThrowable unless the sidecar has served the call
     */
    public function accept(ResponseInterface|\Throwable $outcome): ResponseInterface
    {
        if ($outcome instanceof \Throwable) {
            throw TransportFailure::of($outcome, !$this->maybeSent);
        }
        $status = $outcome->getStatusCode();
        if ($status < 300 || $status < 400 && $this->forwarded) {
            return $outcome;
        }

        throw DaprException::fromResponse(
            $outcome,
            $status < 400 ? null : RequestException::create($this->request->toPsr(), $outcome),
        );
    }
}
