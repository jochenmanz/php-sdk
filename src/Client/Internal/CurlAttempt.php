<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * One time that a {@see CurlRequest} is sent, and the head of its answer.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — reads the head of an answer and explains a failure
final class CurlAttempt
{
    private const string HEADER_LINE = '/^([^\s:]+):[ \t]*(.*?)[ \t]*\r?$/m';

    /** `CURL_READFUNC_ABORT`, which PHP defines from 8.6 on. */
    private const int ABORT = 0x1000_0000;

    public readonly \CurlHandle $handle;

    /** Status line and headers of the final answer. */
    private string $head = '';
    private bool $isHeadComplete = false;

    /** Why the body of the request has ended early. */
    private ?\Throwable $unreadable = null;

    /**
     * @param \Closure(string): int $receiveBody takes a piece of the body and returns how many bytes it has taken
     *
     * @throws \RuntimeException when the body of the request cannot be read
     */
    public function __construct(
        private readonly CurlRequest $request,
        \Closure $receiveBody,
    ) {
        $this->handle = curl_init();
        curl_setopt_array($this->handle, [
            CURLOPT_HEADERFUNCTION => $this->receiveHeader(...),
            CURLOPT_WRITEFUNCTION => static fn(\CurlHandle $_, string $bytes): int => $receiveBody($bytes),
        ] + $request->curlOptions());
        if ($request->body instanceof StreamInterface) {
            curl_setopt($this->handle, CURLOPT_READFUNCTION, $this->readBody(...));
        }
    }

    private function readBody(\CurlHandle $_, mixed $__, int $length): string|int
    {
        try {
            return $this->request->body instanceof StreamInterface ? $this->request->body->read($length) : '';
        } catch (\Throwable $unreadable) {
            $this->unreadable = $unreadable;

            return self::ABORT;
        }
    }

    private function receiveHeader(\CurlHandle $_, string $line): int
    {
        if ($this->isHeadComplete) {
            return strlen($line); // a trailer
        }
        if (trim($line) !== '') {
            $this->head .= $line;
        } elseif (preg_match('#^HTTP/\S+ 1\d\d#', $this->head) === 1) {
            $this->head = ''; // informational; the answer follows
        } else {
            $this->isHeadComplete = true;
        }

        return strlen($line);
    }

    public function hasHead(): bool
    {
        return $this->isHeadComplete;
    }

    /**
     * @param int $error what cURL reports, `0` as long as nothing has gone wrong
     * @param bool $maybeSent whether the sidecar may have received an earlier attempt
     *
     * @return ResponseInterface|DaprException the answer, whatever its status
     */
    public function outcome(int $error, StreamInterface $body, bool $maybeSent): ResponseInterface|DaprException
    {
        return $error === 0 && $this->isHeadComplete ? $this->answer($body) : $this->failure($error, $maybeSent);
    }

    private function answer(StreamInterface $body): ResponseInterface|DaprException
    {
        $status = [];
        $fields = [];
        preg_match('#^HTTP/(\S+) (\d+) ?([^\r\n]*)#', $this->head, $status);
        // A line that starts with a space continues the one before.
        $head = preg_replace('/\r\n[ \t]+/', ' ', $this->head);
        preg_match_all(self::HEADER_LINE, (string) $head, $fields, PREG_SET_ORDER);
        $headers = [];
        foreach ($fields as [$_, $name, $value]) {
            $headers[$name][] = $value;
        }
        try {
            $answer = new Response((int) ($status[2] ?? 0), $headers, $body, $status[1] ?? '', $status[3] ?? '');
        } catch (\InvalidArgumentException $malformed) {
            return new SidecarUnavailable(
                "The Dapr sidecar sent something other than an HTTP response: {$malformed->getMessage()}",
                previous: $malformed,
            );
        }

        return $answer->hasHeader('Content-Encoding') ? self::decoded($answer) : $answer;
    }

    /** cURL has decoded the body, so these headers no longer describe it. */
    private static function decoded(ResponseInterface $answer): ResponseInterface
    {
        foreach (['Content-Encoding', 'Content-Length'] as $name) {
            $value = $answer->getHeader($name);
            if ($value !== []) {
                $answer = $answer->withoutHeader($name)->withHeader('x-encoded-' . strtolower($name), $value);
            }
        }

        return $answer;
    }

    /**
     * @param int $error what cURL reports
     * @param bool $maybeSent whether the sidecar may have received an earlier attempt
     */
    public function failure(int $error, bool $maybeSent): DaprException
    {
        if ($this->unreadable !== null) {
            return new SidecarUnavailable(
                "The body of the request could not be read: {$this->unreadable->getMessage()}",
                previous: $this->unreadable,
            );
        }
        $reason = curl_error($this->handle);
        if ($error === 0) {
            $reason = 'The connection closed before the answer was complete';
        } elseif ($reason === '') {
            $reason = (string) curl_strerror($error);
        }
        $reason .= " (cURL error {$error}, {$this->request->method} {$this->request->path})";
        if ($this->isHeadComplete) {
            // The sidecar was reached and may have acted, so this must not look like a SidecarUnavailable.
            $status = (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE);

            return new DaprException(
                "The Dapr sidecar's answer did not complete: {$reason}",
                $status,
                statusCode: $status,
            );
        }
        $message = "The Dapr sidecar could not be reached: {$reason}";

        return $maybeSent || $this->maybeSent() ? new SidecarUnavailable($message) : new ConnectionFailed($message);
    }

    /** Whether the sidecar may have received any of it. */
    public function maybeSent(): bool
    {
        return curl_getinfo($this->handle, CURLINFO_REQUEST_SIZE) !== 0;
    }

    /** Takes the callbacks from the handle, which would otherwise keep this object until the next garbage collection. */
    public function close(): void
    {
        curl_setopt_array($this->handle, [
            CURLOPT_HEADERFUNCTION => null,
            CURLOPT_WRITEFUNCTION => null,
            CURLOPT_READFUNCTION => null,
        ]);
    }
}
