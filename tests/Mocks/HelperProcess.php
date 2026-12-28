<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use RuntimeException;

/**
 * A process that helps a test, such as a server. It ends with the test process at the latest, whatever has ended that one: see
 * `helper-process.php`, which runs it. Tests start every process that could go on alone in this way.
 *
 * Needs the pipes of a Unix system, such as Linux or macOS.
 */
final class HelperProcess
{
    /**
     * @param resource $process
     * @param resource $lifeline nobody else has it, so the system closes it when this process ends
     * @param resource|null $output
     * @param resource|null $errors
     */
    private function __construct(
        private $process,
        private $lifeline,
        public readonly mixed $output,
        public readonly mixed $errors,
    ) {}

    /**
     * @param list<string> $command
     * @param bool $hasOutput whether {@see $output} gives the standard output, which is lost otherwise
     * @param bool $hasErrors whether {@see $errors} gives the error output, which is lost otherwise
     * @param array<string, string> $environment in addition to the one of this process
     * @param float $limit seconds after which it is killed; 0 for none
     */
    public static function start(
        array $command,
        bool $hasOutput = false,
        bool $hasErrors = false,
        array $environment = [],
        float $limit = 0.0,
    ): self {
        // ['null'], because Infection replaces the file streams that ['file', '/dev/null', 'w'] needs. Without its
        // configuration, PHP starts four times as fast.
        $process = proc_open(
            [PHP_BINARY, '-n', dirname(__DIR__) . '/Fixtures/helper-process.php', (string) $limit, ...$command],
            [['pipe', 'r'], $hasOutput ? ['pipe', 'w'] : ['null'], $hasErrors ? ['pipe', 'w'] : ['null']],
            $pipes,
            env_vars: $environment + getenv(),
        );

        return $process === false
            ? throw new RuntimeException("Cannot start {$command[0]}")
            : new self($process, $pipes[0], $pipes[1] ?? null, $pipes[2] ?? null);
    }

    /** @param int $signal SIGTERM by default; as a number, because `ext-pcntl` may be missing */
    public function signal(int $signal = 15): void
    {
        @fwrite($this->lifeline, chr($signal)); // fails when it has ended already
    }

    /**
     * Waits until it ends by itself.
     *
     * @return int its exit code, or 128 and the number of the signal that has ended it
     */
    public function wait(): int
    {
        // proc_close() would close the lifeline first
        while (($status = proc_get_status($this->process))['running']) {
            usleep(2_000);
        }

        return $status['exitcode'];
    }

    /** Ends it with SIGTERM, and with SIGKILL if it is still there after two seconds. */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            fclose($this->lifeline);
            proc_close($this->process);
        }
    }
}
