<?php

declare(strict_types=1);

/**
 * Starts Redis, Dapr and the actors on ports of their own, and stops only these.
 *
 * DAPR_DIR has the binaries of a Dapr release as daprd/daprd, placement/placement and scheduler/scheduler;
 * REDIS_SERVER is a redis-server.
 */
final class Stack
{
    /** Several stacks can run at the same time when PORTS differs: 23000 (default), 24000, ... */
    private readonly int $ports;
    public readonly string $directory;
    /** @var array<string, resource> */
    private array $processes = [];

    public function __construct(
        private readonly bool $isWeb = false,
        private readonly bool $keepActive = false,
        private readonly float $storeDelay = 0.0,
    ) {
        $this->ports = (int) (getenv('PORTS') ?: 23000);
        $this->directory = sys_get_temp_dir() . '/plain-state-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/components', recursive: true);
        // Redis, or a proxy in front of it that adds a delay
        $redis = $storeDelay > 0 ? $this->port(379) + 1 : $this->port(379);
        file_put_contents($this->directory . '/components/statestore.yaml', str_replace(
            'REDIS_PORT',
            (string) $redis,
            (string) file_get_contents(__DIR__ . '/components/statestore.yaml'),
        ));
        register_shutdown_function($this->stop(...));
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static fn() => exit(143));
        pcntl_signal(SIGINT, static fn() => exit(130));

        $this->start('redis', [getenv('REDIS_SERVER'), '--port', (string) $this->port(379), '--bind', '127.0.0.1', '--save', '', '--dir', $this->directory]);
        if ($storeDelay > 0) {
            $this->start('proxy', ['python3', __DIR__ . '/slow-proxy.py', (string) $redis, (string) $this->port(379), (string) $storeDelay]);
        }
        $dapr = getenv('DAPR_DIR');
        $this->start('placement', ["{$dapr}/placement/placement", '--port', (string) $this->port(540), '--initial-cluster', 'dapr-placement-0=127.0.0.1:' . $this->port(543), '--healthz-port', (string) $this->port(541), '--metrics-port', (string) $this->port(542)]);
        $this->start('scheduler', [
            "{$dapr}/scheduler/scheduler", '--port', (string) $this->port(550), '--healthz-port', (string) $this->port(551), '--metrics-port', (string) $this->port(552),
            '--etcd-data-dir', $this->directory . '/etcd', '--etcd-client-port', (string) $this->port(553),
            '--etcd-initial-cluster', 'dapr-scheduler-server-0=http://localhost:' . $this->port(554),
        ]);
        $this->startApp();
        $this->startSidecar();
    }

    private function port(int $offset): int
    {
        return $this->ports + $offset;
    }

    public function startSidecar(): void
    {
        $this->start('daprd', [
            getenv('DAPR_DIR') . '/daprd/daprd', '--app-id', 'plain-state', '--dapr-http-port', (string) $this->port(500),
            '--dapr-grpc-port', (string) $this->port(510), '--dapr-internal-grpc-port', (string) $this->port(520), '--metrics-port', (string) $this->port(530),
            '--placement-host-address', 'localhost:' . $this->port(540), '--scheduler-host-address', 'localhost:' . $this->port(550),
            '--resources-path', $this->directory . '/components',
            ...($this->isWeb ? ['--app-port', (string) $this->port(600)] : []),
        ]);
        $deadline = microtime(true) + 20;
        while ($this->call('Plain', 'warm-up', 'nothing', timeout: 1000)[0] !== 200) {
            if (microtime(true) > $deadline || !proc_get_status($this->processes['app'])['running']) {
                throw new RuntimeException("Dapr is not ready, see {$this->directory}");
            }
            usleep(100_000);
        }
    }

    public function signal(string $name, int $signal): void
    {
        posix_kill(proc_get_status($this->processes[$name])['pid'], $signal);
    }

    /** Waits until a killed process has ended. */
    public function waitFor(string $name): void
    {
        while (proc_get_status($this->processes[$name])['running']) {
            usleep(1000);
        }
        unset($this->processes[$name]);
    }

    /** @return array{int, mixed} status and result; status 0 without an answer */
    public function call(string $type, string $id, string $method, mixed $argument = null, int $timeout = 30_000): array
    {
        $curl = $this->request($type, $id, $method, $argument);
        curl_setopt($curl, CURLOPT_TIMEOUT_MS, $timeout);
        $body = curl_exec($curl);

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($body) ? json_decode($body, true) : null];
    }

    public function request(string $type, string $id, string $method, mixed $argument = null): CurlHandle
    {
        $curl = curl_init('http://127.0.0.1:' . $this->port(500) . "/v1.0/actors/{$type}/{$id}/method/{$method}");
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($argument),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => 30_000,
        ]);

        return $curl;
    }

    /** @return array<string, mixed> what Redis has for an actor, without Dapr */
    public function stored(string $type, string $id): array
    {
        $redis = stream_socket_client('tcp://127.0.0.1:' . $this->port(379));
        $command = static function (string ...$parts) use ($redis): mixed {
            fwrite($redis, '*' . count($parts) . "\r\n" . implode('', array_map(
                static fn(string $part): string => '$' . strlen($part) . "\r\n{$part}\r\n",
                $parts,
            )));
            $read = static function () use ($redis, &$read): mixed {
                $line = rtrim((string) fgets($redis));
                $rest = (int) substr($line, 1);

                return match ($line[0]) {
                    '*' => array_map(static fn(): mixed => $read(), $rest > 0 ? range(1, $rest) : []),
                    '$' => $rest < 0 ? null : substr((string) stream_get_contents($redis, $rest + 2), 0, $rest),
                    default => $line,
                };
            };

            return $read();
        };
        $values = [];
        foreach ($command('KEYS', "plain-state||{$type}||{$id}||*") as $key) {
            $value = $command('HGET', $key, 'data');
            $values[substr(strrchr($key, '|'), 1)] = json_decode((string) $value, true);
        }
        ksort($values);

        return $values;
    }

    /** @return list<string> */
    public function lines(string $log): array
    {
        return file("{$this->directory}/{$log}", FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function stop(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            proc_terminate($process, SIGCONT);
            proc_terminate($process, SIGKILL);
        }
        $this->processes = [];
        // The web server's workers are its children and end with it
    }

    private function startApp(): void
    {
        foreach (['app', 'times'] as $log) {
            touch("{$this->directory}/{$log}.log");
        }
        $environment = [
            ...getenv(),
            'DAPR_HTTP_PORT' => (string) $this->port(500),
            'DAPR_GRPC_PORT' => (string) $this->port(510),
            'APP_LOG' => $this->directory . '/app.log',
            'TIMES_LOG' => $this->directory . '/times.log',
            'SIGNAL_FILE' => $this->directory . '/signal',
            'KEEP_ACTIVE' => $this->keepActive ? '1' : '0',
        ];
        $this->start('app', $this->isWeb
            ? [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-S', '127.0.0.1:' . $this->port(600), __DIR__ . '/web.php']
            : [PHP_BINARY, __DIR__ . '/worker.php'], $environment);
    }

    /** @param list<string> $command */
    private function start(string $name, array $command, ?array $environment = null): void
    {
        $log = ['file', "{$this->directory}/{$name}.out", 'a'];
        $process = proc_open($command, [['null'], $log, $log], $pipes, env_vars: $environment);
        $this->processes[$name] = is_resource($process) ? $process : throw new RuntimeException("Cannot start {$name}");
    }
}
