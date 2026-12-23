<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

/**
 * One time that a {@see DirectRequest} is sent, and what arrives for it.
 *
 * @internal
 */
final class DirectAttempt
{
    private const string STATUS_LINE = '#^HTTP/(\d(?:\.\d)?) ([2-5]\d\d)(?: ([\x20-\x7E]*))?\r\n#';
    private const string HEADER_LINE = '/^([a-zA-Z0-9\'`#$%&*+.^_|~!-]+):[ \t]*(.*?)[ \t]*\r$/m';

    /** Headers that Guzzle checks against each other or renames. */
    private const string ENCODING_LINE = '/^(?:content|transfer)-encoding:/mi';

    public readonly \CurlHandle $handle;

    /** Status line and headers of the final answer. */
    private string $head = '';
    private bool $isHeadComplete = false;

    /** @var resource like Guzzle's: in memory, and in a file once it is large */
    private $body;

    public function __construct(
        private readonly DirectRequest $request,
    ) {
        $this->body = Utils::tryFopen('php://temp', 'w+');
        $this->handle = curl_init();
        curl_setopt_array($this->handle, $request->curlOptions());
        curl_setopt($this->handle, CURLOPT_HEADERFUNCTION, $this->receiveHeader(...));
        curl_setopt($this->handle, CURLOPT_WRITEFUNCTION, $this->receiveBody(...));
    }

    /**
     * @param int $error what cURL reports
     *
     * @return ResponseInterface|\Throwable the answer, whatever its status, or the exception Guzzle would throw
     */
    public function outcome(int $error): ResponseInterface|\Throwable
    {
        return (
            ($error === 0 && $this->isHeadComplete ? $this->plainAnswer() : null) ?? GuzzleVerdict::of(
                $this->request,
                $this->handle,
                $error,
                $this->head === '' ? [] : explode("\r\n", rtrim($this->head)),
                $this->isHeadComplete,
                $this->body,
            )
        );
    }

    /** Whether the sidecar may have received any of it. */
    public function maybeSent(): bool
    {
        return curl_getinfo($this->handle, CURLINFO_REQUEST_SIZE) !== 0;
    }

    /** Takes the callbacks from the handle, which would otherwise keep this object until the next garbage collection. */
    public function close(): void
    {
        curl_reset($this->handle);
    }

    private function receiveHeader(\CurlHandle $_, string $line): int
    {
        if (str_starts_with($line, 'HTTP/')) { // the final answer may follow an informational one
            $this->head = '';
            $this->isHeadComplete = false;
        }
        if ($this->isHeadComplete) {
            return strlen($line); // a trailer
        }
        if (trim($line) === '') {
            $this->isHeadComplete = true;
        } else {
            $this->head .= $line;
        }

        return strlen($line);
    }

    private function receiveBody(\CurlHandle $_, string $bytes): int
    {
        return (int) fwrite($this->body, $bytes);
    }

    /** The answer, unless it needs what Guzzle does with unusual ones. */
    private function plainAnswer(): ?ResponseInterface
    {
        $status = [];
        $fields = [];
        if (
            preg_match(self::STATUS_LINE, $this->head, $status) !== 1
            || preg_match(self::ENCODING_LINE, $this->head) === 1
        ) {
            return null;
        }
        $count = preg_match_all(self::HEADER_LINE, $this->head, $fields, PREG_SET_ORDER);
        if ($count !== (substr_count($this->head, "\n") - 1)) {
            return null;
        }
        $headers = [];
        foreach ($fields as [$_, $name, $value]) {
            $headers[$name][] = $value;
        }
        rewind($this->body);

        return new Response((int) $status[2], $headers, new Stream($this->body), $status[1], $status[3] ?? '');
    }
}
