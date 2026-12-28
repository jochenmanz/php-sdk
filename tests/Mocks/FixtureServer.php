<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use PHPUnit\Framework\Assert;

final readonly class FixtureServer
{
    private function __construct(
        private HelperProcess $process,
        public int $port,
    ) {}

    public static function start(string $script): ?self
    {
        if (trim((string) shell_exec('command -v python3')) === '') {
            return null;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        Assert::assertNotFalse($socket, (string) $error);
        $port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        $process = HelperProcess::start(['python3', $script, (string) $port]);
        for ($attempt = 0; $attempt < 2000; ++$attempt) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $connectErrno, $connectError, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return new self($process, $port);
            }
            usleep(5_000);
        }
        $process->stop();
        Assert::fail("Fixture server {$script} failed to start");
    }

    public function stop(): void
    {
        $this->process->stop();
    }
}
