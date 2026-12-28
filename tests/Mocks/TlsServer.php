<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use PHPUnit\Framework\Assert;

/**
 * A server with a certificate of its own for `localhost`, in a process of its own, because a TLS handshake needs both sides at
 * the same time. It accepts one connection and prints the first bytes that it receives over TLS.
 */
final class TlsServer
{
    private const string SCRIPT = <<<'PHP'
        $context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'alpn_protocols' => 'h2']]);
        $server = stream_socket_server('tcp://127.0.0.1:0', context: $context);
        echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
        $socket = stream_socket_accept($server, 10);
        stream_set_timeout($socket, 5);
        echo @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) ? fread($socket, 14) : '';
        PHP;

    /**
     * @param resource $process
     * @param resource $output
     */
    private function __construct(
        private $process,
        private $output,
        public readonly string $certificate,
        public readonly int $port,
    ) {}

    /**
     * @return string a file with a certificate for the host and its key
     */
    public static function certificateFor(string $host): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = openssl_csr_new(['commonName' => $host], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
        openssl_pkey_export($key, $private);
        $file = (string) tempnam(sys_get_temp_dir(), 'dapr-tls-');
        file_put_contents($file, $certificate . $private);

        return $file;
    }

    public static function start(string $host = 'localhost'): self
    {
        $file = self::certificateFor($host);
        $process = proc_open([PHP_BINARY, '-r', self::SCRIPT, $file], [['null'], ['pipe', 'w'], ['null']], $pipes);
        Assert::assertIsResource($process);

        return new self($process, $pipes[1], $file, (int) fgets($pipes[1]));
    }

    /**
     * Ends the server.
     *
     * @return string what it has received
     */
    public function received(): string
    {
        $received = (string) stream_get_contents($this->output);
        proc_close($this->process);
        unlink($this->certificate);

        return $received;
    }
}
