<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\DaprException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

/**
 * A call whose answer the caller reads piece by piece. It has a cURL loop of its own, which runs only while the caller
 * waits for the answer or reads it, so the sidecar never sends much more than the caller takes.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — the loops of a call that no scheduler drives
final class StreamedCall
{
    /** Longest wait in seconds while cURL has nothing to report. */
    private const float LONGEST_WAIT = 1.0;

    private const int PIECE = 65_536;

    private readonly CurlLoop $curl;
    private readonly CurlAttempt $attempt;

    /** @var resource what has arrived: in memory, and in a file if a long request gets a long answer meanwhile */
    private $arrived;
    private int $written = 0;
    private int $read = 0;

    /** What cURL reports at the end, `0` for no error. */
    private ?int $error = null;

    /**
     * @param int $timeout milliseconds the call may take without any progress, `0` for no limit
     *
     * @throws DaprException when the body of the request cannot be read
     */
    private function __construct(
        CurlRequest $request,
        private readonly int $timeout,
    ) {
        $this->arrived = Utils::tryFopen('php://temp', 'w+');
        $this->attempt = new CurlAttempt($request, $this->receive(...));
        $this->curl = new CurlLoop();
        $this->curl->add($this->attempt->handle, function (int $error): void {
            $this->error = $error;
        });
    }

    private function receive(string $bytes): int
    {
        fseek($this->arrived, $this->written);
        $written = (int) fwrite($this->arrived, $bytes);
        $this->written += $written;

        return $written;
    }

    /**
     * Blocks until the headers of the answer have arrived and the body of the request has been taken from its stream.
     *
     * @throws DaprException unless the sidecar serves the call
     */
    public static function send(
        CurlRequest $request,
        CallPolicy $policy,
        bool $forwarded,
        int $timeout,
    ): ResponseInterface {
        $started = (int) hrtime(true);
        $maybeSent = false;
        $attempts = 0;
        while (true) {
            ++$attempts;
            $call = new self($request, $timeout);
            $outcome = $call->answer($maybeSent);
            $backoff = $policy->backoff($request, $attempts, $outcome);
            if ($backoff === null) {
                return $policy->accept($request, $started, $forwarded, $outcome);
            }
            $maybeSent = $maybeSent || $call->attempt->maybeSent();
            unset($call, $outcome); // before the pause, so that the connection closes
            usleep(max(0, $backoff * 1000));
        }
    }

    private function answer(bool $maybeSent): ResponseInterface|DaprException
    {
        $this->curl->proceed();
        while ($this->error === null && !($this->attempt->hasHead() && $this->attempt->hasTakenBody())) {
            $this->proceed();
        }
        // An answer that breaks off later fails while it is read.
        $error = $this->attempt->hasHead() && $this->attempt->hasTakenBody() ? 0 : $this->error;
        $body = new StreamedBody($this->read(...), $this->close(...));

        return $this->attempt->outcome($error ?? 0, $body, $maybeSent);
    }

    /**
     * @return string|false `false` at the end
     *
     * @throws DaprException when the answer breaks off
     */
    private function read(): string|false
    {
        while ($this->read === $this->written && $this->error === null) {
            $this->proceed();
        }
        if ($this->read < $this->written) {
            return $this->takeArrived();
        }

        return $this->error === 0 ? false : throw $this->attempt->failure($this->error ?? 0, true);
    }

    private function takeArrived(): string
    {
        fseek($this->arrived, $this->read);
        $piece = (string) fread($this->arrived, self::PIECE);
        $this->read += strlen($piece);
        if ($this->read === $this->written) {
            ftruncate($this->arrived, 0);
            $this->read = 0;
            $this->written = 0;
        }

        return $piece;
    }

    /** Waits for progress and gives up when there is none for too long. */
    private function proceed(): void
    {
        $before = $this->attempt->progress();
        $began = hrtime(true);
        do {
            $left = $this->timeout === 0 ? INF : ($this->timeout / 1000) - ((hrtime(true) - $began) / 1e9);
            if ($left <= 0) {
                $this->error = CURLE_OPERATION_TIMEDOUT;

                return;
            }
            $this->curl->wait(min(self::LONGEST_WAIT, $left));
            $this->curl->proceed();
        } while ($this->error === null && $this->attempt->progress() === $before);
    }

    /** Ends the call, also in the middle of the answer. */
    private function close(): void
    {
        $this->curl->remove($this->attempt->handle);
        $this->attempt->close();
    }
}
