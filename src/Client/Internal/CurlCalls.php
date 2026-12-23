<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Internal\NetworkTicker;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils as Psr7;
use Psr\Http\Message\ResponseInterface;

/**
 * The calls of a client that are in flight, each with its retries. The scheduler polls them while tasks wait.
 *
 * @internal
 */
final class CurlCalls implements NetworkTicker
{
    /** Longest wait in seconds while cURL has nothing to report. */
    private const float LONGEST_WAIT = 1.0;

    private readonly CurlLoop $curl;

    /** @var array<int, CurlCall> by its ID */
    private array $calls = [];

    /** @var array<int, int> when to repeat a call, in nanoseconds of `hrtime()`, by the ID of the call */
    private array $retryAt = [];

    public function __construct(
        private readonly CallPolicy $policy,
    ) {
        $this->curl = new CurlLoop();
    }

    /**
     * @param bool $forwarded whether a redirect is the answer of an invoked app
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public function start(CurlRequest $request, bool $forwarded): PromiseInterface
    {
        $call = new CurlCall($request, $forwarded, self::now(), $this->waitFor(...), $this->drop(...));
        $this->calls[spl_object_id($call)] = $call;
        $this->send($call);

        return $call->answer;
    }

    #[\Override]
    public function tick(): void
    {
        if ($this->calls === []) {
            return;
        }
        foreach ($this->retryAt as $id => $time) {
            if ($time <= self::now()) {
                unset($this->retryAt[$id]);
                $this->send($this->calls[$id]);
            }
        }
        $this->curl->proceed();
    }

    #[\Override]
    public function wait(float $seconds): void
    {
        $untilRetry = $this->retryAt === [] ? $seconds : (min($this->retryAt) - self::now()) / 1e9;
        $this->curl->wait(max(0.0, min($seconds, $untilRetry)));
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->calls);
    }

    private function waitFor(CurlCall $call): void
    {
        $this->tick();
        while (array_key_exists(spl_object_id($call), $this->calls)) {
            $this->wait(self::LONGEST_WAIT);
            $this->tick();
            Utils::queue()->run();
        }
    }

    private function send(CurlCall $call): void
    {
        $body = Psr7::tryFopen('php://temp', 'w+'); // in memory, and in a file once it is large
        try {
            $attempt = new CurlAttempt($call->request, static fn(string $bytes): int => (int) fwrite($body, $bytes));
        } catch (\RuntimeException $unreadable) {
            unset($this->calls[spl_object_id($call)]);
            $call->answer->reject(
                new SidecarUnavailable("The request could not be sent: {$unreadable->getMessage()}", 0, $unreadable),
            );

            return;
        }
        $call->attempt = $attempt;
        ++$call->attempts;
        $this->curl->add($attempt->handle, function (int $error) use ($call, $attempt, $body): void {
            $this->attemptEnded($call, $attempt, $error, $body);
        });
    }

    /**
     * @param resource $body
     */
    private function attemptEnded(CurlCall $call, CurlAttempt $attempt, int $error, $body): void
    {
        rewind($body);
        $outcome = $attempt->outcome($error, new Stream($body), $call->maybeSent);
        $call->maybeSent = $call->maybeSent || $attempt->maybeSent();
        $call->attempt = null;
        $attempt->close();
        $backoff = $this->policy->backoff($call->request, $call->attempts, $outcome);
        if ($backoff !== null) {
            $this->retryAt[spl_object_id($call)] = self::now() + ($backoff * 1_000_000);

            return;
        }
        unset($this->calls[spl_object_id($call)]);
        try {
            $call->answer->resolve($this->policy->accept($call->request, $call->started, $call->forwarded, $outcome));
        } catch (\Throwable $failure) { // also a logger's: it fails its own call and no other
            $call->answer->reject($failure);
        }
    }

    private function drop(CurlCall $call): void
    {
        unset($this->calls[spl_object_id($call)], $this->retryAt[spl_object_id($call)]);
        if ($call->attempt !== null) {
            $this->curl->remove($call->attempt->handle);
            $call->attempt->close();
            $call->attempt = null;
        }
    }

    private static function now(): int
    {
        return (int) hrtime(true);
    }
}
