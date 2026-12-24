<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Psr\Http\Message\StreamInterface;

/**
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — translates each part of a request into cURL's options
final readonly class CurlRequest
{
    /** What needs no encoding in a path; a query may also contain question marks. */
    private const string PATH = '#^/(?:[a-zA-Z0-9_\-.~!$&\'()*+,;=:@/]|%[0-9A-Fa-f]{2})*$#D';
    private const string QUERY = '#^(?:[a-zA-Z0-9_\-.~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*$#D';

    /**
     * @param string $path of the URL
     * @param int $timeout in milliseconds, `0` for none
     * @param int $connectTimeout in milliseconds, `0` for cURL's default of 300 seconds
     * @param bool $asksFirst whether to wait for the sidecar's go-ahead before the body is sent
     *
     * @throws \InvalidArgumentException when the method could break the message
     */
    // @mago-expect lint:excessive-parameter-list — the parts of an HTTP request
    public function __construct(
        public string $method,
        public string $url,
        public string $path,
        public HeaderFields $headers,
        #[\SensitiveParameter]
        public string|StreamInterface $body,
        private int $timeout,
        private int $connectTimeout,
        private bool $asksFirst,
    ) {
        if (preg_match(HeaderFields::TOKEN, $method) !== 1) {
            throw new \InvalidArgumentException('The HTTP method is not valid');
        }
    }

    /**
     * @param string|array<array-key, mixed> $query
     *
     * @return string path and query
     *
     * @throws \InvalidArgumentException when one of them is not percent-encoded
     */
    public static function target(string $path, string|array $query): string
    {
        $query = is_array($query) ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $query;
        if (preg_match(self::PATH, $path) !== 1 || preg_match(self::QUERY, $query) !== 1) {
            throw new \InvalidArgumentException('The path and the query of a request must be percent-encoded');
        }

        return $query === '' ? $path : "{$path}?{$query}";
    }

    /** Whether the same body can be sent once more. */
    public function isRepeatable(): bool
    {
        return is_string($this->body) || $this->body->isSeekable();
    }

    /**
     * @return array<int, mixed>
     *
     * @throws \RuntimeException when the body cannot be read from its start
     */
    public function curlOptions(): array
    {
        $options = [
            CURLOPT_URL => $this->url,
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true, // the answer of a proxy is not the one of the sidecar
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_ENCODING => '', // decodes an answer that is compressed although nobody has asked for it
            CURLOPT_TIMEOUT_MS => $this->timeout,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeout,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) { // since libcurl 7.85, which deprecates the other one
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($this->isLocal()) {
            $options[CURLOPT_PROXY] = ''; // a proxy from the environment could not reach this machine
        }
        if ($this->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $this->method;
        }
        if (min($this->connectTimeout ?: 1000, $this->timeout ?: 1000) < 1000) {
            $options[CURLOPT_NOSIGNAL] = true; // cURL's signals count whole seconds
        }

        return $options + $this->bodyOptions();
    }

    /**
     * Whether the URL leads to this machine, as Go, and so Dapr, decides it for `http_proxy`.
     */
    private function isLocal(): bool
    {
        $host = strtolower(trim((string) parse_url($this->url, PHP_URL_HOST), '[]'));

        return (
            $host === 'localhost'
            || $host === '::1'
            || str_starts_with($host, '127.')
            && filter_var($host, FILTER_VALIDATE_IP) !== false
        );
    }

    /**
     * @return array<int, mixed>
     */
    private function bodyOptions(): array
    {
        $lines = [...$this->headers->lines(), $this->asksFirst ? 'Expect: 100-continue' : 'Expect:'];
        if ($this->headers->get('accept-encoding') === []) {
            $lines[] = 'Accept-Encoding:'; // which CURLOPT_ENCODING would add
        }
        if ($this->body instanceof StreamInterface) {
            return [CURLOPT_HTTPHEADER => $lines] + self::streamOptions($this->body);
        }
        if ($this->body !== '') {
            return [CURLOPT_HTTPHEADER => $lines, CURLOPT_POSTFIELDS => $this->body];
        }
        if ($this->method === 'POST' || $this->method === 'PUT') {
            $lines[] = 'Content-Length: 0';
        }

        return [CURLOPT_HTTPHEADER => $lines];
    }

    /**
     * @return array<int, mixed>
     */
    private static function streamOptions(StreamInterface $body): array
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $size = $body->getSize();

        return (
            [
                CURLOPT_UPLOAD => true,
                // cURL repeats a request on its own when a kept connection has died, but cannot rewind the body.
                CURLOPT_FRESH_CONNECT => true,
            ] + ($size === null ? [] : [CURLOPT_INFILESIZE => $size - $body->tell()])
        );
    }
}
