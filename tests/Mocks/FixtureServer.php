<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use PHPUnit\Framework\Assert;

/**
 * A fixture HTTP server started from a Python script on a free local port, for tests that need a real socket.
 */
final class FixtureServer
{
    /**
     * @param resource $process
     */
    private function __construct(
        private $process,
        public readonly int $port,
    ) {}

    /**
     * Starts `python3 $script <port>` and waits until it accepts connections. Null when python3 is not installed.
     */
    public static function start(string $script): ?self
    {
        if (trim((string) shell_exec('command -v python3')) === '') {
            return null;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        Assert::assertNotFalse($socket, (string) $error);
        $port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        $process = proc_open(
            ['python3', $script, (string) $port],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        Assert::assertIsResource($process);
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $connectErrno, $connectError, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return new self($process, $port);
            }
            usleep(50_000);
        }
        proc_terminate($process);
        proc_close($process);
        Assert::fail("the fixture server {$script} did not start");
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
