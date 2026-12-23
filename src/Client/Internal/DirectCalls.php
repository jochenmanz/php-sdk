<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Internal\NetworkTicker;
use Dapr\Concurrency\Internal\Scheduler;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends the ordinary calls of a Dapr client straight through cURL. Guzzle prepares and checks a request for far more
 * cases than a call to the sidecar has, which costs several times as much CPU time as the request itself.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — the life of a call, from its request through its attempts to its answer
final class DirectCalls implements NetworkTicker
{
    /** Longest wait in seconds while cURL has nothing to report. */
    private const float LONGEST_WAIT = 1.0;

    /** @var \WeakMap<Client, self>|null */
    private static ?\WeakMap $byClient = null;

    private readonly CurlLoop $curl;
    private readonly ?CallLog $log;

    /** What the stack was composed to when the SDK had created it. */
    private readonly mixed $handler;

    /** @var array<int, DirectCall> by its ID */
    private array $calls = [];

    /** @var array<int, int> when to repeat a call, in nanoseconds of `hrtime()`, by the ID of the call */
    private array $retryAt = [];

    /**
     * @param HandlerStack<mixed> $stack
     */
    private function __construct(
        private readonly DirectRequests $requests,
        private readonly HandlerStack $stack,
        ?LoggerInterface $logger,
        private readonly int $retries,
    ) {
        $this->handler = $stack->resolve();
        $this->curl = new CurlLoop();
        $this->log = $logger === null ? null : new CallLog($logger);
    }

    /**
     * Has the handlers that use `$client` send their ordinary calls directly, where that is possible.
     */
    public static function speedUp(Client $client, ?LoggerInterface $logger, int $retries): void
    {
        // @mago-expect analysis:mixed-assignment — client options are untyped; checked right below
        $stack = $client->getConfig('handler');
        $requests = DirectRequests::like($client);
        if ($stack instanceof HandlerStack && $requests !== null) {
            self::$byClient ??= new \WeakMap();
            self::$byClient[$client] = new self($requests, $stack, $logger, $retries);
            Scheduler::get()->attach(self::$byClient[$client]);
        }
    }

    public static function of(Client $client): ?self
    {
        return self::$byClient[$client] ?? null;
    }

    /**
     * @param array<string, mixed> $options as in {@see \Dapr\Client\Transport\SidecarTransport::request()}
     *
     * @return PromiseInterface<ResponseInterface, mixed>|null `null` when Guzzle has to send the call
     */
    public function request(string $method, string $path, #[\SensitiveParameter] array $options): ?PromiseInterface
    {
        // A handler or middleware that an application has added since has to see every call.
        $request = $this->stack->resolve() === $this->handler
            ? $this->requests->prepare($method, $path, $options)
            : null;
        if ($request === null) {
            return null;
        }
        $call = new DirectCall(
            $request,
            ($options['forwarded'] ?? false) === true,
            self::now(),
            $this->waitFor(...),
            $this->drop(...),
        );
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

    private function waitFor(DirectCall $call): void
    {
        $this->tick();
        while (array_key_exists(spl_object_id($call), $this->calls)) {
            $this->wait(self::LONGEST_WAIT);
            $this->tick();
            Utils::queue()->run();
        }
    }

    private function send(DirectCall $call): void
    {
        $attempt = new DirectAttempt($call->request);
        $call->attempt = $attempt;
        ++$call->attempts;
        $this->curl->add($attempt->handle, function (int $error) use ($call, $attempt): void {
            $this->attemptEnded($call, $attempt, $error);
        });
    }

    private function attemptEnded(DirectCall $call, DirectAttempt $attempt, int $error): void
    {
        $outcome = $attempt->outcome($error);
        $call->maybeSent = $call->maybeSent || $outcome instanceof \Throwable && $attempt->maybeSent();
        $call->attempt = null;
        $attempt->close();
        if ($this->shouldRepeat($call, $outcome)) {
            $backoff = RetryingCall::backoff($call->attempts) * 1_000_000;
            $this->retryAt[spl_object_id($call)] = self::now() + $backoff;

            return;
        }
        unset($this->calls[spl_object_id($call)]);
        try {
            $this->log?->ended($call->request->method, $call->request->path, $call->started, $outcome);
            $call->answer->resolve($call->accept($outcome));
        } catch (\Throwable $failure) { // also a logger's: it fails its own call and no other
            $call->answer->reject($failure);
        }
    }

    private function shouldRepeat(DirectCall $call, ResponseInterface|\Throwable $outcome): bool
    {
        if ($call->attempts > $this->retries) {
            return false;
        }

        return $outcome instanceof ResponseInterface
            ? $outcome->getStatusCode() === 503 && IdempotentRetry::isRetryable($call->request->toPsr(), $outcome, null)
            : IdempotentRetry::isRetryable($call->request->toPsr(), null, $outcome);
    }

    private function drop(DirectCall $call): void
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
