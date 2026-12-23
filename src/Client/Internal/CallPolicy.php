<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\DaprException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * What a client does with the outcome of an attempt: repeat the call, or log it and hand it to the caller.
 *
 * @internal
 */
final readonly class CallPolicy
{
    private const int FIRST_BACKOFF_MS = 100;
    private const int LONGEST_BACKOFF_MS = 2000;

    public function __construct(
        public int $retries,
        private ?LoggerInterface $logger,
    ) {}

    /**
     * @param int $attempts so far
     *
     * @return ?int milliseconds until the next attempt, `null` when the call has ended
     */
    public function backoff(CurlRequest $request, int $attempts, ResponseInterface|DaprException $outcome): ?int
    {
        if ($attempts > $this->retries || !IdempotentRetry::isAllowed($request, $outcome)) {
            return null;
        }

        return min(self::FIRST_BACKOFF_MS * (2 ** ($attempts - 1)), self::LONGEST_BACKOFF_MS);
    }

    /**
     * @param int $started from `hrtime(true)`
     * @param bool $forwarded whether a redirect is the answer of an invoked app
     *
     * @throws DaprException unless the sidecar has served the call
     */
    public function accept(
        CurlRequest $request,
        int $started,
        bool $forwarded,
        ResponseInterface|DaprException $outcome,
    ): ResponseInterface {
        $this->log($request, $started, $outcome);
        if ($outcome instanceof DaprException) {
            throw $outcome;
        }
        $status = $outcome->getStatusCode();

        // Redirects are not followed, so an unexpected one means that the call was not served.
        return $status >= 200 && ($status < 300 || $status < 400 && $forwarded)
            ? $outcome
            : throw DaprException::fromResponse($outcome);
    }

    private function log(CurlRequest $request, int $started, ResponseInterface|DaprException $outcome): void
    {
        if ($this->logger === null) {
            return;
        }
        $context = [
            'method' => $request->method,
            'uri' => $request->path, // query values may be private (state metadata, configuration keys)
            'status' => $outcome instanceof ResponseInterface ? $outcome->getStatusCode() : null,
            'ms' => round((hrtime(true) - $started) / 1e6, 1),
        ];
        if ($outcome instanceof ResponseInterface) {
            $this->logger->debug('Dapr {method} {uri} answered {status} in {ms} ms', $context);

            return;
        }
        $this->logger->debug('Dapr {method} {uri} failed after {ms} ms: {error}', [
            ...$context,
            'error' => $outcome::class,
        ]);
    }
}
