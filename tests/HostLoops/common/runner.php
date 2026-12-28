<?php

declare(strict_types=1);


namespace Dapr\Tests\HostLoops;

use Dapr\Tests\Mocks\HelperProcess;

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

    $cases = array_filter(explode("\n", trim($listOut)));
    if ($cases === []) {
        fwrite(STDERR, "no cases found: cases.php --list returned an empty table\n");
        exit(1);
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

        $fixture = HelperProcess::start([PHP_BINARY, __DIR__ . '/fixture.php', (string) $port]);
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
        fwrite(STDERR, sprintf("fixture on %s, php %s, %s\n", $base, PHP_VERSION, $runtimeSummary));

        foreach ($cases as $name) {
            if ($only !== null && !in_array($name, $only, true)) {
                continue;
            }
            [$exit, $out, $err] = runChild([PHP_BINARY, $casesFile, $name, $base], 60);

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
            if (!$ok) {
                $failed = true;
            }
            $detail = $result;
            unset($detail['ok'], $detail['wall'], $detail['leaked']);
            $rows[] = [
                $name,
                $skipped ? 'SKIP' : ($ok ? 'ok' : 'FAIL'),
                isset($result['wall']) ? sprintf('%.3f', $result['wall']) : '-',
                $result['leaked'] ?? '-',
                json_encode($detail, JSON_UNESCAPED_SLASHES),
            ];
        }

        if ($rows === []) {
            fwrite(STDERR, "no cases ran (check --only filter)\n");
            $failed = true;
        }
    } finally {
        isset($fixture) && $fixture->stop();
    }

    foreach ($rows as $row) {
        printf("%-38s %-7s wall=%-6s leaked=%-3s %s\n", ...$row);
    }
    if (isset($options['json'])) {
        file_put_contents((string) $options['json'], json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    exit($failed ? 1 : 0);
}

/**
 * @param list<string> $command
 *
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function runChild(array $command, int $timeoutSeconds): array
{
    $process = HelperProcess::start($command, hasOutput: true, hasErrors: true, limit: $timeoutSeconds);
    stream_set_blocking($process->output, false);
    stream_set_blocking($process->errors, false);
    $out = $err = '';
    while (!feof($process->output) || !feof($process->errors)) {
        $out .= (string) stream_get_contents($process->output);
        $err .= (string) stream_get_contents($process->errors);
        usleep(20_000);
    }
    $exit = $process->wait();
    if ($exit === 128 + 9) {
        $err .= sprintf("\nended by SIGKILL, which is what happens after %d s", $timeoutSeconds);
    }

    return [$exit, $out, $err];
}

function clipOutput(string $s): string
{
    return strlen($s) > 900 ? substr($s, 0, 450) . ' [...] ' . substr($s, -450) : $s;
}
