<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Whoever stops a test process, such as Infection after its timeout, does not know of the helpers that the test has started.
 */
final class HelperProcessTest extends TestCase
{
    /** What a test process does to get each kind of helper, and a part of the command that then runs. */
    private const array HELPERS = [
        'app on the web server of PHP' => ['WebServer::start("tests/Fixtures/workflow-app.php")', 'workflow-app.php'],
        'server with exact answers' => ['FixtureServer::start("tests/Client/Internal/Transport/raw-answers-server.py")', 'raw-answers-server.py'],
        'server with large answers' => ['FixtureServer::start("tests/Client/Internal/Transport/backpressure-server.py")', 'backpressure-server.py'],
        'server with TLS' => ['TlsServer::start()', 'dapr-tls-'],
        'sidecar that pings' => ['HelperProcess::start([PHP_BINARY, "tests/Fixtures/pinging-sidecar.php"])', 'pinging-sidecar.php'],
        'app that blocks' => ['HelperProcess::start([PHP_BINARY, "tests/Fixtures/locked-actor.php", "hang"])', 'locked-actor.php'],
        'command that ignores the request to end' => [
            'HelperProcess::start([PHP_BINARY, "-r", "pcntl_signal(SIGTERM, SIG_IGN); while (true) { sleep(60); } // stubborn"])',
            'stubborn',
        ],
    ];

    public function testNoHelperOutlivesATestProcessThatIsKilled(): void
    {
        $hasPython = trim((string) shell_exec('command -v python3')) !== '';
        $helpers = array_filter(self::HELPERS, static fn(array $helper): bool => $hasPython || !str_contains($helper[1], '.py'));
        $code = 'namespace Dapr\Tests\Mocks; chdir($argv[1]); require "vendor/autoload.php"; $helper = %s; echo getmypid(), "\n"; while (true) { sleep(60); }';
        $parents = array_map(static fn(array $helper): HelperProcess => HelperProcess::start(
            [PHP_BINARY, '-r', sprintf($code, $helper[0]), dirname(__DIR__, 2)],
            hasOutput: true,
        ), $helpers);
        $watched = [];
        foreach ($helpers as $name => [, $command]) {
            $parent = (int) fgets($parents[$name]->output);
            // The parent goes on as soon as the launcher runs, so the helper itself may come a moment later
            for ($try = 0; ($ids = self::descendants($parent, $command)) === [] && $try < 200; $try++) {
                usleep(20_000);
            }
            self::assertNotSame([], $ids, "{$name} does not run");
            $watched[$name] = $ids;
            $parents[$name]->signal(9);
        }

        for ($try = 0; ($left = array_filter(array_map(self::running(...), $watched))) !== [] && $try < 250; $try++) {
            usleep(20_000);
        }
        self::assertSame([], $left, 'Still there five seconds after their parents');
    }

    public function testAHelperEndsWithItsOwnExitCodeOrAtItsLimit(): void
    {
        $own = HelperProcess::start(['sh', '-c', 'echo out; echo error >&2; exit 7'], hasOutput: true, hasErrors: true);
        self::assertSame(["out\n", "error\n", 7], [stream_get_contents($own->output), stream_get_contents($own->errors), $own->wait()]);
        self::assertSame(128 + 15, HelperProcess::start(['sh', '-c', 'kill -TERM $$'])->wait());
        self::assertSame(128 + 9, HelperProcess::start(['sleep', '60'], limit: 0.1)->wait());
    }

    /** It would otherwise try to write for ever, as fast as it can. */
    public function testASidecarWhoseClientIsGoneDoesNotGoOnWriting(): void
    {
        $sidecar = HelperProcess::start([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $sidecar = new Dapr\Tests\Mocks\GrpcServer(accepted: $server);
            fclose($client);
            $sidecar->write(Dapr\Grpc\Internal\Http2\Frame::PING, 0, 0, 'are you?');
            echo 'done';
            PHP, dirname(__DIR__, 2) . '/vendor/autoload.php'], hasOutput: true, limit: 10.0);

        self::assertSame(['done', 0], [stream_get_contents($sidecar->output), $sidecar->wait()]);
    }

    public function testEveryHelperIsStartedInThisWay(): void
    {
        $others = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__))) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\bproc_open\((?!\))/', (string) file_get_contents($file->getPathname())) === 1) {
                $others[] = $file->getFilename();
            }
        }
        sort($others);

        self::assertSame(['HelperProcess.php', 'helper-process.php'], $others, 'Use HelperProcess::start()');
    }

    /** @return list<int> process IDs of the helper below the test process, with everything between them */
    private static function descendants(int $parent, string $command): array
    {
        $processes = [];
        // Symfony's console sets COLUMNS. Without `-ww`, `ps` would cut the commands off there.
        foreach (explode("\n", trim((string) shell_exec('ps -ww -A -o pid=,ppid=,args='))) as $line) {
            [$id, $above, $arguments] = [...preg_split('/\s+/', trim($line), 3) ?: [], '', ''];
            $processes[(int) $above][(int) $id] = $arguments;
        }
        $found = [];
        $isThere = false;
        for ($next = [$parent]; $next !== [];) {
            $below = $processes[array_shift($next)] ?? [];
            $next = [...$next, ...array_keys($below)];
            $found = [...$found, ...array_keys($below)];
            $isThere = $isThere || array_any($below, static fn(string $arguments): bool => (
                str_contains($arguments, $command) && !str_contains($arguments, 'helper-process.php')
            ));
        }

        return $isThere ? $found : [];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<string>
     */
    private static function running(array $ids): array
    {
        $lines = explode("\n", trim((string) shell_exec('ps -ww -o pid=,stat=,args= -p ' . implode(',', $ids))));

        return array_values(array_filter($lines, static fn(string $line): bool => preg_match('/^\s*\d+\s+[^Z\s]/', $line) === 1));
    }
}
