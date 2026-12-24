<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Grpc\Internal\Endpoint;

/**
 * Holds the connection of a worker to the sidecar in a small PHP process.
 *
 * The sidecar pings a connection every ten seconds and closes it when no answer comes, but PHP cannot answer while an
 * activity or a handler blocks. The sidecar would then deliver the same work again, without end.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per way the process can fail to start
final class RelayProcess
{
    private const string SCRIPT = __DIR__ . '/../../Resources/relay-to-sidecar.php';

    /** Seconds that PHP may take to start. */
    private const float START_TIME = 5.0;

    private const float PAUSE = 0.002;

    /** Settings that may come from the command line of the worker, which the new process does not inherit. */
    private const array TLS_SETTINGS = ['openssl.cafile', 'openssl.capath'];

    private const int KILL = 9;

    /**
     * @param resource $process
     * @param resource $socket leads to the sidecar
     */
    private function __construct(
        private $process,
        public readonly mixed $socket,
    ) {}

    /**
     * @return self|null null where PHP cannot start another PHP process
     *
     * @throws ConnectionFailed when the sidecar cannot be reached
     */
    public static function start(Endpoint $endpoint, float $timeout): ?self
    {
        $relay = self::open($endpoint, $timeout);
        if ($relay === null) {
            return null;
        }
        try {
            $answer = $relay->answer($timeout + self::START_TIME);
        } catch (\Throwable $failure) {
            $relay->stop();
            throw $failure;
        }
        if ($answer === "\n") {
            return $relay;
        }
        $relay->stop();

        return $answer === '' ? null : throw new ConnectionFailed(trim($answer));
    }

    public function stop(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        proc_terminate($this->process, self::KILL);
        proc_close($this->process);
    }

    private static function open(Endpoint $endpoint, float $timeout): ?self
    {
        // The binary of other SAPIs runs no script, and PHP cannot pass sockets on as such on Windows.
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
            return null;
        }
        $settings = ['-d', 'display_errors=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file='];
        foreach (self::TLS_SETTINGS as $name) {
            array_push($settings, '-d', "{$name}=" . (string) ini_get($name));
        }
        $target = [$endpoint->host, (string) $endpoint->port, $endpoint->tls ? 'tls' : 'plain', (string) $timeout];
        $pipes = [];
        // @mago-expect analysis:possibly-invalid-argument — the analyzer does not know the descriptor `socket`
        $process = proc_open(
            [PHP_BINARY, ...$settings, self::SCRIPT, ...$target],
            [['socket'], ['null'], ['null']],
            $pipes,
        );
        $socket = $pipes[0] ?? null;
        if ($process === false || $socket === null) {
            return null;
        }
        stream_set_blocking($socket, false);

        return new self($process, $socket);
    }

    /**
     * Reads the first line: empty when the connection is there, or why it is not.
     *
     * @return string '' when the process has not worked at all
     */
    private function answer(float $timeout): string
    {
        $answer = '';
        for ($until = (hrtime(true) / 1e9) + $timeout; !str_ends_with($answer, "\n");) {
            // Reads no further than the line, so that the frames after it are left for the connection
            $answer .= (string) fgets($this->socket);
            if (feof($this->socket) || (hrtime(true) / 1e9) > $until) {
                break;
            }
            Concurrent::delay(self::PAUSE);
        }

        return str_ends_with($answer, "\n") ? $answer : '';
    }
}
