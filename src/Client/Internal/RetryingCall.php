<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Wraps a request and all its retries in a single promise. Cancelling this promise cancels the active attempt (or
 * backoff timer) and prevents further retries. Guzzle's built-in retry middleware chains promises, so cancelling the
 * outer promise only reaches the first attempt.
 *
 * @internal
 */
final class RetryingCall
{
    private const int FIRST_BACKOFF_MS = 100;
    private const int LONGEST_BACKOFF_MS = 2000;

    private RetryPhase $phase = RetryPhase::Attempting;
    private int $retried = 0;
    /** @var PromiseInterface<ResponseInterface, mixed> */
    private PromiseInterface $attempt;
    /** @var Promise<ResponseInterface, mixed> */
    private Promise $result;

    /**
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed> $next
     * @param array<array-key, mixed> $options
     * @param callable(int, ?ResponseInterface, ?\Throwable): bool $shouldRetry receives prior retry count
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
            // Throwing inside a promise callback would reject an unobserved promise; reject the outer promise instead.
            $this->phase = RetryPhase::Settled;
            $this->result->reject($failure);
        }

        return true;
    }

    /** Milliseconds to wait before the given retry, counted from 1. */
    public static function backoff(int $retry): int
    {
        return min(self::FIRST_BACKOFF_MS * (2 ** ($retry - 1)), self::LONGEST_BACKOFF_MS);
    }
}
