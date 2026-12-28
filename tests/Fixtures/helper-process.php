<?php

declare(strict_types=1);

/*
 * Runs a command for `Mocks\HelperProcess`, and ends it when the process that has started this one is gone. That one holds the other
 * end of the standard input, which the system closes with it, also after a SIGKILL. The command could not notice it by itself: PHP's web
 * server, for example, runs no code between two requests.
 *
 *     php -n helper-process.php <seconds until it is killed, 0 for no limit> <command> [argument ...]
 *
 * Each byte on the standard input is the number of a signal for the command. Ends with the exit code of the command.
 */

const GRACE = 2.0; // seconds between the request to end and the SIGKILL
const TERMINATE = 15;
const KILL = 9;

$now = static fn(): float => hrtime(true) / 1e9;
$killAt = (float) $argv[1] > 0 ? $now() + (float) $argv[1] : INF;
// The command has the writing end of the last pipe until it ends, so its end is noticed at once.
$process = proc_open(array_slice($argv, 2), [['null'], 3 => ['pipe', 'w']], $pipes);
if ($process === false) {
    exit(127);
}
// Whoever reads the output of the command waits until nobody has it open any more.
fclose(STDOUT);
fclose(STDERR);
stream_set_blocking(STDIN, false);

$isEnding = false;
$end = static function () use ($process, $now, &$isEnding, &$killAt): void {
    if (!$isEnding) {
        $isEnding = true;
        $killAt = min($killAt, $now() + GRACE);
        proc_terminate($process, TERMINATE);
    }
};
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
        pcntl_signal($signal, $end);
    }
}

$open = ['parent' => STDIN, 'command' => $pipes[3]];
while (($status = proc_get_status($process))['running']) {
    if ($now() > $killAt) {
        proc_terminate($process, KILL);
    }
    $readable = $open;
    $none = null;
    $isAboutToEnd = !array_key_exists('command', $open);
    if ($open === []) {
        usleep(2_000);
    } elseif (!@stream_select($readable, $none, $none, 0, $isAboutToEnd ? 2_000 : 200_000)) {
        continue; // nothing has happened, or a signal has arrived
    }
    if (array_key_exists('command', $readable)) {
        unset($open['command']);
    }
    if (array_key_exists('parent', $readable)) {
        foreach (str_split((string) fread(STDIN, 16)) as $signal) {
            $signal === '' || proc_terminate($process, ord($signal));
        }
        if (feof(STDIN)) {
            unset($open['parent']);
            $end();
        }
    }
}
exit($status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']);
