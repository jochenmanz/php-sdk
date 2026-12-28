<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use PHPUnit\Framework\Assert;

/**
 * Runs a script on PHP's own web server, in another process.
 */
final readonly class WebServer
{
    private function __construct(
        private HelperProcess $process,
        public string $url,
    ) {}

    /**
     * @param array<string, string> $environment in addition to the one of this process
     * @param list<string> $settings options for PHP
     */
    public static function start(string $script, array $environment = [], array $settings = []): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $command = [PHP_BINARY, ...$settings, '-S', $address, $script];
        $server = new self(HelperProcess::start($command, hasErrors: true, environment: $environment), "http://{$address}");
        for ($giveUp = hrtime(true) + 10e9; hrtime(true) < $giveUp; usleep(5_000)) {
            // Refused while the server is still starting
            $connection = @stream_socket_client("tcp://{$address}");
            if ($connection !== false) {
                fclose($connection);

                return $server;
            }
        }
        Assert::fail('The web server has not started: ' . $server->stop());
    }

    /**
     * @return string what the server has logged
     */
    public function stop(): string
    {
        $this->process->signal();
        $log = (string) stream_get_contents($this->process->errors);
        $this->process->stop();

        return $log;
    }
}
