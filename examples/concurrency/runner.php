<?php

declare(strict_types=1);

/**
 * Shared child-process runner for the Swoole, Amp and ReactPHP host checks.
 *
 * Starts examples/concurrency/fixture.php on a free port, lists cases via `<casesFile> --list`, runs each case in
 * its own PHP process, requires both a valid passing RESULT line and exit code 0, fails when zero cases ran, and
 * tears down the owned fixture and any active case child on normal exit, exceptions, and handled termination signals.
 */

namespace Dapr\Examples\Concurrency;

/**
 * @param list<string> $argv
 */
function runHostSuite(string $casesFile, string $runtimeSummary, array $argv = []): never
{
    $options = getopt('', ['only::', 'json::']);
    $only = isset($options['only']) ? explode(',', (string) $options['only']) : null;

    [$listExit, $listOut, $listErr] = runChild([PHP_BINARY, $casesFile, '--list'], 30);
    if ($listExit !== 0) {
        fwrite(STDERR, sprintf("cases.php --list failed with exit %d: %s\n", $listExit, trim($listErr . $listOut)));
        exit(1);
    }

    $cases = [];
    foreach (explode("\n", trim($listOut)) as $line) {
        if (!str_contains($line, "\t")) {
            continue;
        }
        [$name, $kind] = explode("\t", $line);
        $cases[$name] = $kind === 'gate';
    }
    if ($cases === []) {
        fwrite(STDERR, "no cases found: cases.php --list returned an empty table\n");
        exit(1);
    }

    $fixture = null;
    $fixturePid = null;
    $activeCase = null;
    $activeCasePid = null;
    $cleaned = false;

    $cleanup = static function () use (&$fixture, &$fixturePid, &$activeCase, &$activeCasePid, &$cleaned): void {
        if ($cleaned) {
            return;
        }
        $cleaned = true;
        if ($activeCasePid !== null) {
            stopProcess($activeCase, $activeCasePid, SIGKILL);
            $activeCase = null;
            $activeCasePid = null;
        }
        if ($fixturePid !== null) {
            stopProcess($fixture, $fixturePid, SIGTERM);
            $fixture = null;
            $fixturePid = null;
        }
    };

    register_shutdown_function($cleanup);
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        $onSignal = static function (int $signal) use ($cleanup): never {
            $cleanup();
            exit(128 + $signal);
        };
        pcntl_signal(SIGTERM, $onSignal);
        pcntl_signal(SIGINT, $onSignal);
    }

    $failed = false;
    $rows = [];
    $all = [];

    try {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            fwrite(STDERR, "failed to allocate a free local port\n");
            exit(1);
        }
        $port = (int) explode(':', (string) stream_socket_get_name($probe, false))[1];
        fclose($probe);

        $fixture = proc_open(
            [PHP_BINARY, __DIR__ . '/fixture.php', (string) $port],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $fixturePipes,
        );
        if (!is_resource($fixture)) {
            fwrite(STDERR, "failed to spawn fixture.php\n");
            exit(1);
        }
        $fixturePid = proc_get_status($fixture)['pid'];
        $base = "http://127.0.0.1:$port";
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $conn = @fsockopen('127.0.0.1', $port);
            if ($conn !== false) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(100_000);
        }
        if (!$ready) {
            fwrite(STDERR, "fixture failed to start on $base\n");
            exit(1);
        }
        fwrite(STDERR, sprintf("fixture pid %d on %s, php %s, %s\n", $fixturePid, $base, PHP_VERSION, $runtimeSummary));

        foreach ($cases as $name => $gate) {
            if ($only !== null && !in_array($name, $only, true)) {
                continue;
            }
            [$exit, $out, $err] = runChild([PHP_BINARY, $casesFile, $name, $base], 60, $activeCase, $activeCasePid);

            $result = null;
            if (preg_match('/^RESULT (.+)$/m', $out, $m)) {
                $decoded = json_decode($m[1], true);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            }
            if ($result === null) {
                $result = [
                    'ok' => false,
                    'crashed' => true,
                    'exit' => $exit,
                    'stderr' => clipOutput(trim($err . $out)),
                ];
            } elseif ($exit !== 0) {
                $result['ok'] = false;
                $result['exit'] = $exit;
                $trimmedErr = trim($err);
                if ($trimmedErr !== '') {
                    $result['stderr'] = clipOutput($trimmedErr);
                }
            }
            $all[$name] = $result;
            $skipped = isset($result['skipped']);
            $ok = ($result['ok'] ?? null) === true && $exit === 0;
            if ($gate && !$ok || $exit !== 0) {
                $failed = true;
            }
            $detail = $result;
            unset($detail['ok'], $detail['wall'], $detail['leaked']);
            $rows[] = [
                $name,
                $skipped ? 'SKIP' : ($ok ? 'ok' : ($gate || $exit !== 0 ? 'FAIL' : 'differs')),
                isset($result['wall']) ? sprintf('%.3f', $result['wall']) : '-',
                $result['leaked'] ?? '-',
                $gate ? 'gate' : 'info',
                json_encode($detail, JSON_UNESCAPED_SLASHES),
            ];
        }

        // the runner must fail when nothing ran: an empty table is not a pass
        if ($rows === []) {
            fwrite(STDERR, "no case ran (--only matched nothing?)\n");
            $failed = true;
        }
    } finally {
        $cleanup();
    }

    foreach ($rows as $row) {
        printf("%-38s %-7s wall=%-6s leaked=%-3s %-5s %s\n", ...$row);
    }
    if (isset($options['json'])) {
        file_put_contents((string) $options['json'], json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    exit($failed ? 1 : 0);
}

/**
 * @param list<string> $command
 * @param resource|null $activeProc
 *
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function runChild(array $command, int $timeoutSeconds, mixed &$activeProc = null, ?int &$activePid = null): array
{
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [-1, '', 'failed to spawn child process'];
    }
    $activeProc = $proc;
    $activePid = proc_get_status($proc)['pid'];
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $deadline = microtime(true) + $timeoutSeconds;
    $exit = -1;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            $err .= sprintf("\ntimed out after %d s", $timeoutSeconds);
            break;
        }
        usleep(20_000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeExit = proc_close($proc);
    if ($exit === -1) {
        $exit = $closeExit;
    }
    $activeProc = null;
    $activePid = null;

    return [$exit, $out, $err];
}

function stopProcess(mixed $proc, int $pid, int $signal): void
{
    if (function_exists('posix_kill')) {
        @posix_kill($pid, $signal);
    } elseif (is_resource($proc)) {
        @proc_terminate($proc, $signal);
    }
    if (!is_resource($proc)) {
        return;
    }
    $deadline = microtime(true) + 1.0;
    while (microtime(true) < $deadline) {
        if (!proc_get_status($proc)['running']) {
            break;
        }
        usleep(10_000);
    }
    if (proc_get_status($proc)['running']) {
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGKILL);
        }
        @proc_terminate($proc, 9);
    }
    @proc_close($proc);
}

function clipOutput(string $s): string
{
    return strlen($s) > 900 ? substr($s, 0, 450) . ' [...] ' . substr($s, -450) : $s;
}
