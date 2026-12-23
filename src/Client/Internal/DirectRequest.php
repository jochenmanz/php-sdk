<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Psr7\Request;

/**
 * One request as {@see DirectCalls} sends it.
 *
 * @internal
 */
final readonly class DirectRequest
{
    /**
     * @param string $path as in the URL
     * @param int $timeout in milliseconds, `0` for none
     * @param int $connectTimeout in milliseconds
     */
    // @mago-expect lint:excessive-parameter-list — the parts of an HTTP request
    public function __construct(
        public string $method,
        private string $url,
        public string $path,
        private HeaderFields $headers,
        #[\SensitiveParameter]
        private string $body,
        private int $timeout,
        private int $connectTimeout,
    ) {}

    /**
     * @return array<int, mixed>
     */
    public function curlOptions(): array
    {
        // cURL adds the first two on its own, and it announces no body that is empty.
        $framing = ['Accept-Encoding:', 'Expect:'];
        if ($this->body === '' && in_array($this->method, ['POST', 'PUT'], true)) {
            $framing[] = 'Content-Length: 0';
        }
        $options = [
            CURLOPT_URL => $this->url,
            CURLOPT_CUSTOMREQUEST => $this->method,
            CURLOPT_HTTPHEADER => [...$framing, ...$this->headers->lines()],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_ENCODING => '', // decodes an answer that is compressed although nobody has asked for it
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT_MS => $this->timeout,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeout,
        ];
        if ($this->body !== '') {
            $options[CURLOPT_POSTFIELDS] = $this->body;
        }
        if ($this->connectTimeout < 1000 || $this->timeout > 0 && $this->timeout < 1000) {
            $options[CURLOPT_NOSIGNAL] = true; // cURL's signals count whole seconds
        }

        return $options;
    }

    public function toPsr(): Request
    {
        return new Request($this->method, $this->url, $this->headers->toPsr(), $this->body);
    }
}
