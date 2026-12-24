<?php

declare(strict_types=1);

/*
 * Usage: php run.php <scenario> [name=value ...]; see readme.md. Needs a running `stack.sh start`.
 */

require __DIR__ . '/app.php';

use Dapr\Actors\ActorProxy;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\State\StateItem;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Psr7\ServerRequest;

$scenario = $argv[1] ?? '';
$options = ['n' => '2000', 'c' => '8', 'callers' => '16', 'work' => 'none', 'kill' => '', 'every' => '8', 'web' => '0', 'broker' => 'pubsub',
    'steps' => '3', 'size' => '100', 'actors' => '200', 'method' => 'add', 'seconds' => '120', 'stall' => '40', 'signal' => 'KILL'];
foreach (array_slice($argv, 2) as $argument) {
    [$name, $value] = explode('=', $argument, 2);
    $options[$name] = array_key_exists($name, $options) ? $value : throw new InvalidArgumentException("No option {$name}");
}
$victims = array_filter(explode(',', $options['kill']));
if (array_diff($victims, ['daprd', 'redis', 'placement', 'scheduler', 'worker', 'web']) !== []) {
    throw new InvalidArgumentException("Cannot kill {$options['kill']}");
}
if (in_array('web', $victims, true) && $options['web'] === '0') {
    throw new InvalidArgumentException('kill=web needs web=<number of PHP workers>');
}
define('OPTIONS', $options);
define('RUN', bin2hex(random_bytes(3)));
putenv('LOAD_RUN=' . RUN);

function option(string $name): string
{
    return OPTIONS[$name];
}

function number(string $name): int
{
    return (int) OPTIONS[$name];
}

/** The worker under test, and what goes wrong around it. */
final class Trouble
{
    /** @var resource|null */
    private static $worker = null;

    /** @var resource|null the app's web server that the worker dispatches to */
    private static $web = null;

    private static string $kind = '';

    private static float $next = INF;

    private static int $turn = 0;

    /** @var array<int, resource> */
    private static array $ended = [];

    public static function startWorker(string $kind): void
    {
        self::$kind = $kind;
        self::$next = option('kill') === '' ? INF : microtime(true) + (float) option('every');
        $command = [PHP_BINARY, __DIR__ . '/worker.php', $kind, option('c')];
        if (number('web') > 0) {
            self::$web ??= self::startWeb();
            $command[] = 'http://127.0.0.1:20980';
        }
        $log = (getenv('LOAD_DIR') ?: '/tmp/dapr-php-load') . "/worker-{$kind}.log";
        self::$worker = proc_open(
            $command,
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            env_vars: ['TOPICS' => topic(), 'BROKER' => option('broker'), 'REPORT' => (string) max(1, intdiv(number('n') * reportFactor(), 20))] + getenv(),
        );
    }

    /** @return resource */
    private static function startWeb()
    {
        $log = (getenv('LOAD_DIR') ?: '/tmp/dapr-php-load') . '/web.log';

        // A session of its own, so that its worker processes can be killed with it
        return proc_open(
            ['setsid', PHP_BINARY, '-S', '127.0.0.1:20980', __DIR__ . '/web.php'],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            env_vars: ['TOPICS' => topic(), 'BROKER' => option('broker'), 'PHP_CLI_SERVER_WORKERS' => option('web')] + getenv(),
        );
    }

    private static function killWeb(): void
    {
        if (self::$web !== null) {
            posix_kill(-proc_get_status(self::$web)['pid'], SIGKILL);
            proc_close(self::$web);
            self::$web = null;
        }
    }

    public static function pid(): int
    {
        return proc_get_status(self::$worker)['pid'];
    }

    /** Called often by the drivers. Restarts what should run, and kills the next victim when it is time. */
    public static function tick(): void
    {
        if (self::$worker !== null && !proc_get_status(self::$worker)['running']) {
            if (option('kill') === '') {
                self::$worker = null;
                throw new RuntimeException('The worker has ended by itself; see worker.log');
            }
            say('the worker has ended, starting another');
            self::$ended[] = self::$worker;
            self::startWorker(self::$kind);
        }
        if (microtime(true) < self::$next) {
            return;
        }
        $victims = explode(',', option('kill'));
        $victim = $victims[self::$turn++ % count($victims)];
        self::$next = microtime(true) + (float) option('every');
        say("kill {$victim}");
        if ($victim === 'worker') {
            posix_kill(self::pid(), option('signal') === 'KILL' ? SIGKILL : SIGTERM);

            return;
        }
        if ($victim === 'web') {
            self::killWeb();
            usleep(500_000);
            self::$web = self::startWeb();

            return;
        }
        passthru(__DIR__ . "/stack.sh kill {$victim}");
        usleep(500_000);
        passthru(__DIR__ . "/stack.sh run {$victim}");
        // The next one comes only after everything had time to recover.
        self::$next = microtime(true) + (float) option('every');
    }

    public static function calm(): void
    {
        self::$next = INF;
    }

    public static function stopWorker(): void
    {
        if (self::$worker === null) {
            self::killWeb();

            return;
        }
        $began = microtime(true);
        proc_terminate(self::$worker, SIGTERM);
        while (proc_get_status(self::$worker)['running'] && (microtime(true) - $began) < 60) {
            usleep(20_000);
        }
        $status = proc_get_status(self::$worker);
        check(
            !$status['running'] && $status['exitcode'] === 0,
            sprintf('worker stopped in %.1f s, exit code %d', microtime(true) - $began, $status['exitcode']),
        );
        proc_terminate(self::$worker, SIGKILL);
        self::$worker = null;
        self::killWeb();
    }
}

function reportFactor(): int
{
    return $GLOBALS['scenario'] === 'workflow' ? number('steps') : 1;
}

function topic(): string
{
    return 'load-' . RUN;
}

function say(string $line): void
{
    fprintf(STDERR, "%s %s\n", date('H:i:s'), $line);
}

/** Repeats a call to the sidecar until it is accepted. */
function insist(Closure $call): mixed
{
    for ($attempt = 1; ; $attempt++) {
        try {
            return $call();
        } catch (DaprException $failure) {
            if ($attempt === 200) {
                throw $failure;
            }
            \Fiber::getCurrent() === null && Trouble::tick();
            Concurrent::delay(0.25);
        }
    }
}

/**
 * Runs `$call` for every number up to `$count`, `$callers` at a time.
 */
function each(int $count, int $callers, Closure $call): void
{
    $next = 0;
    $caller = static function () use (&$next, $count, $call): void {
        while ($next < $count) {
            $call(++$next);
        }
    };
    // A task of its own, because the callers may all wait for an answer.
    Concurrent::race(
        static fn(): array => Concurrent::all(...array_fill(0, $callers, $caller)),
        static function (): never {
            while (true) {
                Trouble::tick();
                Concurrent::delay(0.1);
            }
        },
    );
}

/** Waits until the hash has `$count` entries or nothing changes any more. */
function await(string $set, int $count): float
{
    $last = -1;
    $changed = microtime(true);
    while (true) {
        Trouble::tick();
        $size = redis()->call('HLEN', counter($set));
        if ($size !== $last) {
            [$last, $changed] = [$size, microtime(true)];
        }
        if ($size >= $count || (microtime(true) - $changed) > number('stall')) {
            return $changed;
        }
        usleep(50_000);
    }
}

/** @return array<string, string> */
function counts(string $set): array
{
    $flat = redis()->call('HGETALL', counter($set));
    $counts = [];
    for ($i = 0; $i < count($flat); $i += 2) {
        $counts[$flat[$i]] = $flat[$i + 1];
    }

    return $counts;
}

function check(bool $isRight, string $text): void
{
    global $hasFailed;
    $hasFailed = ($hasFailed ?? false) || !$isRight;
    printf("%s  %s\n", $isRight ? 'ok    ' : 'FAILED', $text);
}

/**
 * Repetitions are right only if something was killed. A worker that is asked to stop finishes and confirms its work.
 *
 * @param array<string, string> $counts
 */
function checkRepeated(string $what, array $counts): void
{
    $repeated = count(array_filter($counts, static fn(string $times): bool => (int) $times > 1));
    $isKilled = option('kill') !== '' && !(option('kill') === 'worker' && option('signal') === 'TERM');
    check($isKilled || $repeated === 0, "{$repeated} {$what} handled more than once");
}

function ids(int $count): array
{
    return array_map(static fn(int $i): string => RUN . "-{$i}", range(1, $count));
}

$scenarios = [
    'topic' => static function (): void {
        $n = number('n');
        $padding = str_repeat('x', number('size'));
        $hasPublishedFirst = option('kill') === '';
        if (!$hasPublishedFirst) {
            Trouble::startWorker('topic');
        }
        // The size of one bulk request is limited.
        $perCall = max(1, min(100, intdiv(8_000_000, number('size') + 200)));
        each((int) ceil($n / $perCall), 4, static function (int $page) use ($n, $padding, $perCall): void {
            $ids = array_slice(ids($n), ($page - 1) * $perCall, $perCall);
            $messages = array_map(static fn(string $id): array => ['event' => [
                'id' => $id, 'work' => option('work'), 'padding' => $padding,
            ]], $ids);
            insist(static function () use ($messages): void {
                $failed = client()->pubsub->publishBulk(option('broker'), topic(), $messages);
                if ($failed->failedMessages !== []) {
                    throw new DaprException('Some entries were not published');
                }
            });
        });
        say("published {$n}");
        $began = microtime(true);
        if ($hasPublishedFirst) {
            Trouble::startWorker('topic');
        }
        $end = await('events', $n);
        Trouble::calm();
        $seen = counts('events');
        check(array_diff(ids($n), array_keys($seen)) === [], sprintf('%d of %d events handled', count($seen), $n));
        checkRepeated('events', $seen);
        printf("        %.0f events/s\n", $n / ($end - $began));
        // What was handled must also be confirmed: nothing may be left for the broker to deliver again.
        for ($try = 0; $try < 80; $try++) {
            $pending = redis()->call('XPENDING', topic(), 'load')[0];
            if ($pending === 0) {
                break;
            }
            Trouble::tick();
            usleep(500_000);
        }
        check($pending === 0, "{$pending} events left unconfirmed");
    },
    'actor' => static function (): void {
        Trouble::startWorker('actor');
        $proxies = array_map(static fn(int $i): ILoadCounter => new ActorProxy(client()->actor)->get(
            ILoadCounter::class, RUN . "-{$i}", 'LoadCounter',
        ), range(0, number('actors') - 1));
        insist(static fn(): int => $proxies[0]->get());
        [$confirmed, $attempts, $failed] = [array_fill(0, count($proxies), 0), array_fill(0, count($proxies), 0), []];
        $method = option('method');
        $outcomes = [];
        $began = microtime(true);
        each(number('n'), number('callers'), static function (int $i) use (
            $proxies, &$confirmed, &$attempts, &$failed, &$outcomes, $method,
        ): void {
            $index = $i % count($proxies);
            $target = $method === 'relay' ? ($index + 1) % count($proxies) : $index;
            $attempts[$target]++;
            try {
                $proxies[$index]->{$method}($method === 'relay' ? RUN . "-{$target}/{$i}" : (string) $i);
                $confirmed[$target]++;
            } catch (DaprException $failure) {
                $outcomes[$i] = date('H:i:s ') . $failure->getMessage();
                $failed[$failure->getMessage()] = ($failed[$failure->getMessage()] ?? 0) + 1;
                Concurrent::delay(0.1);
            }
        });
        $seconds = microtime(true) - $began;
        Trouble::calm();
        $lost = $invented = 0;
        foreach ($proxies as $index => $proxy) {
            $count = insist(static fn(): int => $proxy->get());
            $lost += max(0, $confirmed[$index] - $count);
            $invented += max(0, $count - $attempts[$index]);
        }
        check($lost === 0, "{$lost} confirmed writes lost");
        check($invented === 0, "{$invented} writes without a call");
        $twice = array_filter(counts('calls'), static fn(string $times): bool => (int) $times > 1);
        check($twice === [], count($twice) . ' calls executed more than once');
        foreach (array_slice($twice, 0, 10, preserve_keys: true) as $call => $times) {
            printf("        call %s was executed %d times; the caller got: %s\n", $call, $times, $outcomes[$call] ?? 'a result');
        }
        check(option('kill') !== '' || $failed === [], array_sum($failed) . ' calls failed');
        arsort($failed);
        foreach (array_slice($failed, 0, 5) as $message => $times) {
            printf("        %5d x %s\n", $times, substr((string) $message, 0, 160));
        }
        printf("        %.0f calls/s\n", number('n') / $seconds);
    },
    'workflow' => static function (): void {
        Trouble::startWorker('workflow');
        [$n, $steps] = [number('n'), number('steps')];
        $kind = option('method') === 'add' ? 'Chain' : option('method');
        $expected = $kind === 'Blobs' ? $steps * number('size') : intdiv($steps * ($steps + 1), 2);
        $input = ['steps' => $steps, 'work' => option('work'), 'size' => number('size')];
        $began = microtime(true);
        $wrong = [];
        each($n, number('callers'), static function (int $i) use ($kind, $input, $expected, &$wrong): void {
            $id = RUN . "-{$i}";
            insist(static function () use ($kind, $input, $id): void {
                try {
                    client()->workflow->schedule($kind, $input, $id);
                } catch (DaprException $failure) {
                    // An attempt without an answer may have been accepted.
                    if (!str_contains($failure->getMessage(), 'already exists')) {
                        throw $failure;
                    }
                }
            });
            $until = microtime(true) + number('seconds');
            do {
                $state = insist(static fn() => client()->workflow->getState($id));
                $state->runtimeStatus->isTerminal() || Concurrent::delay($GLOBALS['options']['n'] < 20 ? 0.5 : 0.05);
            } while (!$state->runtimeStatus->isTerminal() && microtime(true) < $until);
            if ($state->runtimeStatus !== WorkflowStatus::Completed || $state->getOutput() !== $expected) {
                $wrong[$id] = "{$state->runtimeStatus->name} " . $state->getFailureMessage();
            } else {
                insist(static fn() => client()->workflow->purge($id));
            }
        });
        $seconds = microtime(true) - $began;
        Trouble::calm();
        check($wrong === [], sprintf('%d of %d workflows completed with the right result', $n - count($wrong), $n));
        foreach (array_slice($wrong, 0, 5) as $id => $text) {
            echo "        {$id}: ", substr($text, 0, 300), "\n";
        }
        $activities = counts('activities');
        if ($kind !== 'Blobs') {
            check(count($activities) === $n * $steps, sprintf('%d of %d activities run', count($activities), $n * $steps));
        }
        checkRepeated('activities', $activities);
        printf("        %.0f workflows/s, %.0f activities/s\n", $n / $seconds, $n * $steps / $seconds);
    },
    'configuration' => static function (): void {
        Trouble::startWorker('configuration');
        sleep(3);
        each(number('n'), 1, static function (int $i): void {
            redis()->call('SET', 'key-' . ($i % 50), RUN . "-{$i}||{$i}");
            Concurrent::delay(0.002);
        });
        $began = microtime(true);
        Trouble::calm();
        $isRight = static function (): bool {
            $applied = counts('configuration');
            foreach (range(max(1, number('n') - 49), number('n')) as $i) {
                if (($applied['key-' . ($i % 50)] ?? null) !== RUN . "-{$i}") {
                    return false;
                }
            }

            return true;
        };
        while (!$isRight() && (microtime(true) - $began) < 90) {
            usleep(20_000);
        }
        check($isRight(), sprintf('every key has its last value %.1f s after the last change', microtime(true) - $began));
    },
    'idle' => static function (): void {
        Trouble::startWorker(option('method') === 'add' ? 'topic' : option('method'));
        for ($second = 0; $second <= number('seconds'); $second += 20) {
            preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents('/proc/' . Trouble::pid() . '/status'), $rss);
            $stat = explode(' ', (string) file_get_contents('/proc/' . Trouble::pid() . '/stat'));
            printf("        %4d s  %d KiB RSS  %.2f s CPU\n", $second, $rss[1], ((int) $stat[13] + (int) $stat[14]) / 100);
            sleep(20);
        }
    },
    // One process serves all kinds of callbacks, as FrankenPHP, RoadRunner or Swoole would let it.
    'handler' => static function (): void {
        $handler = app([topic()]);
        $n = number('n');
        report('start');
        for ($i = 1; $i <= $n; $i++) {
            $request = match ($i % 4) {
                0 => new ServerRequest('PUT', '/actors/LoadCounter/' . RUN . '-' . ($i % 5000) . '/method/echo', [], '"x"'),
                1 => new ServerRequest('POST', '/dapr/pubsub/pubsub/' . topic(), [], json_encode([
                    'id' => (string) $i, 'type' => 't', 'source' => 's', 'specversion' => '1.0',
                    'datacontenttype' => 'application/json', 'data' => ['id' => (string) ($i % 100)],
                ])),
                2 => new ServerRequest('GET', '/no/such/route'),
                3 => new ServerRequest('DELETE', '/actors/LoadCounter/' . RUN . '-' . (($i + 1) % 5000)),
            };
            $status = $handler->handle($request->withHeader('dapr-api-token', 'load'))->getStatusCode();
            if ($status !== [200, 200, 404, 200][$i % 4]) {
                check(false, "callback {$i} answered {$status}");
                break;
            }
            if (($i % intdiv($n, 10)) === 0) {
                report((string) $i);
            }
        }
    },
    'group' => static function (): void {
        $n = number('n');
        client()->state->save('statestore', new StateItem(RUN, 1));
        report('start');
        for ($i = 1; $i <= $n; $i++) {
            $get = static fn(): mixed => client()->state->get('statestore', RUN)->value;
            $all = Concurrent::all($get, static fn(): array => Concurrent::all($get, $get), $get);
            Concurrent::race($get, static fn() => Concurrent::delay(5.0));
            try {
                Concurrent::all($get, static fn() => throw new RuntimeException('on purpose'), $get);
            } catch (RuntimeException) {
            }
            if (($i % intdiv($n, 10)) === 0) {
                report((string) $i);
            }
        }
    },
];

if (!array_key_exists($scenario, $scenarios)) {
    fwrite(STDERR, 'Scenarios: ' . implode(', ', array_keys($scenarios)) . "\n");
    exit(1);
}
try {
    $scenarios[$scenario]();
} finally {
    Trouble::stopWorker();
}
exit($hasFailed ?? false ? 1 : 0);
