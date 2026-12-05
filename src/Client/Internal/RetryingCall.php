<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * One call and its retries, as one promise. Cancelling that promise cancels the attempt in flight, or the one waiting
 * out its backoff, and no further attempt is started: Guzzle's own retry middleware chains the attempts, so a
 * cancellation reaches only the first one, which has settled by then.
 *
 * @internal
 */
final class RetryingCall
{
    private const int FIRST_BACKOFF_MS = 100;
    private const int LONGEST_BACKOFF_MS = 2000;

    private RetryPhase $phase = RetryPhase::Attempting;
    private int $retried = 0;
    /** @var PromiseInterface<ResponseInterface, mixed> the attempt in flight, or backing off */
    private PromiseInterface $attempt;
    /** @var Promise<ResponseInterface, mixed> */
    private Promise $result;

    /**
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed> $next
     * @param array<array-key, mixed> $options
     * @param callable(int, ?ResponseInterface, ?\Throwable): bool $shouldRetry gets the retries done so far
     */
    public function __construct(
        private $next,
        private readonly RequestInterface $request,
        private readonly array $options,
        private $shouldRetry,
    ) {}

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public function start(): PromiseInterface
    {
        $this->result = new Promise($this->waitForResult(...), $this->cancel(...));
        $this->send($this->options);

        return $this->result;
    }

    private function waitForResult(): void
    {
        while ($this->phase === RetryPhase::Attempting) {
            $this->attempt->wait(false);
            Utils::queue()->run(); // runs answered() or failed(), which may start the next attempt
        }
    }

    private function cancel(): void
    {
        $this->phase = RetryPhase::Cancelled;
        $this->attempt->cancel();
    }

    /**
     * @param array<array-key, mixed> $options
     */
    private function send(array $options): void
    {
        $this->attempt = ($this->next)($this->request, $options);
        $this->attempt->then($this->answered(...), $this->failed(...));
    }

    private function answered(ResponseInterface $response): void
    {
        if ($this->retry($response, null)) {
            return;
        }
        $this->phase = RetryPhase::Settled;
        $this->result->resolve($response);
    }

    private function failed(mixed $reason): void
    {
        if ($this->retry(null, $reason instanceof \Throwable ? $reason : null)) {
            return;
        }
        $this->phase = RetryPhase::Settled;
        $this->result->reject($reason);
    }

    /** Starts the next attempt when the policy asks for one, unless the caller cancelled. True when this call goes on. */
    private function retry(?ResponseInterface $response, ?\Throwable $failure): bool
    {
        if ($this->phase === RetryPhase::Cancelled) {
            return true;
        }
        if (!($this->shouldRetry)($this->retried, $response, $failure)) {
            return false;
        }
        ++$this->retried;
        try {
            $this->send(['delay' => self::backoff($this->retried)] + $this->options);
        } catch (\Throwable $failure) {
            // Guzzle would reject the promise this runs in, which nobody holds: the caller's promise must settle
            $this->phase = RetryPhase::Settled;
            $this->result->reject($failure);
        }

        return true;
    }

    /** Milliseconds before the n-th retry: 100, 200, 400 ... up to 2000. */
    private static function backoff(int $retry): int
    {
        return min(self::FIRST_BACKOFF_MS * (2 ** ($retry - 1)), self::LONGEST_BACKOFF_MS);
    }
}
