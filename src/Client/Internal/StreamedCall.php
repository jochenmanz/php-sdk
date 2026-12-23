<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\DaprException;
use Psr\Http\Message\ResponseInterface;

/**
 * A call whose answer the caller reads piece by piece. It has a cURL loop of its own, which runs only while the caller
 * waits for the answer or reads it, so the sidecar never sends much more than the caller takes.
 *
 * @internal
 */
final class StreamedCall
{
    /** Longest wait in seconds while cURL has nothing to report. */
    private const float LONGEST_WAIT = 1.0;

    private readonly CurlLoop $curl;
    private readonly CurlAttempt $attempt;
    private string $arrived = '';

    /** What cURL reports at the end, `0` for no error. */
    private ?int $error = null;

    private function __construct(CurlRequest $request)
    {
        $this->attempt = new CurlAttempt($request, function (string $bytes): int {
            $this->arrived .= $bytes;

            return strlen($bytes);
        });
        $this->curl = new CurlLoop();
        $this->curl->add($this->attempt->handle, function (int $error): void {
            $this->error = $error;
        });
    }

    /**
     * Blocks until the headers of the answer have arrived.
     *
     * @throws DaprException unless the sidecar serves the call
     */
    public static function send(CurlRequest $request, CallPolicy $policy, bool $forwarded): ResponseInterface
    {
        $started = (int) hrtime(true);
        $maybeSent = false;
        $attempts = 0;
        while (true) {
            ++$attempts;
            $call = new self($request);
            $outcome = $call->answer($maybeSent);
            $backoff = $policy->backoff($request, $attempts, $outcome);
            if ($backoff === null) {
                return $policy->accept($request, $started, $forwarded, $outcome);
            }
            $maybeSent = $maybeSent || $call->attempt->maybeSent();
            $call->attempt->close();
            usleep(max(0, $backoff * 1000));
        }
    }

    private function answer(bool $maybeSent): ResponseInterface|DaprException
    {
        $this->curl->proceed();
        while (!$this->attempt->hasHead() && $this->error === null) {
            $this->proceed();
        }

        // An answer that breaks off later fails while it is read.
        $error = $this->attempt->hasHead() ? 0 : $this->error ?? 0;

        return $this->attempt->outcome($error, new StreamedBody($this->read(...)), $maybeSent);
    }

    /**
     * @return string|false `false` at the end
     *
     * @throws DaprException when the answer breaks off
     */
    private function read(): string|false
    {
        while ($this->arrived === '' && $this->error === null) {
            $this->proceed();
        }
        if ($this->arrived !== '') {
            $arrived = $this->arrived;
            $this->arrived = '';

            return $arrived;
        }
        $failure = $this->error === 0 ? null : $this->attempt->failure($this->error ?? 0, true);
        $this->attempt->close();

        return $failure === null ? false : throw $failure;
    }

    private function proceed(): void
    {
        $this->curl->wait(self::LONGEST_WAIT);
        $this->curl->proceed();
    }
}
