<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\ReentrantConfig;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class SharedCount
{
    public int $count = 0;
}

#[ActorInterface]
interface SharedCounter
{
    public function add(int $amount): int;

    public function rest(): void;
}

final class SharedCounterActor extends Actor implements SharedCounter
{
    public static int $goodbyes = 0;

    /** @var list<Closure(): mixed> what happens elsewhere while a call runs, one for each call */
    public static array $meanwhile = [];

    #[\Override]
    public function add(int $amount): int
    {
        $state = $this->state(SharedCount::class);
        $count = $state->count;
        (array_shift(self::$meanwhile) ?? static fn(): null => null)();

        return $state->count = $count + $amount;
    }

    #[\Override]
    public function rest(): void
    {
        (array_shift(self::$meanwhile) ?? static fn(): null => null)();
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$goodbyes++;
    }
}

/**
 * Dapr lets the next call of an actor in when the caller of the running one has gone, also into another PHP process. Two app
 * handlers stand for two processes here: they have no memory in common.
 */
final class TurnLockTest extends TestCase
{
    private FakeSidecar $sidecar;

    private TopicLogger $logger;

    private string $temporary;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->logger = new TopicLogger();
        $this->temporary = sys_get_temp_dir();
        SharedCounterActor::$meanwhile = [];
        SharedCounterActor::$goodbyes = 0;
    }

    public function testACallIsRefusedWhileAnotherProcessRunsOneOfTheSameActor(): void
    {
        [$one, $other] = [$this->process(), $this->process()];
        $meanwhile = [];
        SharedCounterActor::$meanwhile = [function () use ($other, &$meanwhile): void {
            $meanwhile = [self::call($other), self::call($other, id: 'b'), self::call($other, 'DELETE', '')];
        }];

        self::assertSame('200 1', self::call($one));
        self::assertStringStartsWith('503 {"errorCode":"ERR_ACTOR_BUSY"', $meanwhile[0]);
        self::assertSame('200 1', $meanwhile[1], 'another actor is free');
        self::assertStringStartsWith('503 ', $meanwhile[2]);
        self::assertSame(0, SharedCounterActor::$goodbyes);
        self::assertSame('200 2', self::call($other), 'nothing was lost, and the actor is free again');
        self::assertSame('200 3', self::call($one), 'no process keeps a copy of the state');
    }

    public function testACallThatFailsFreesTheActor(): void
    {
        SharedCounterActor::$meanwhile = [static fn() => throw new \RuntimeException('broken')];

        self::assertStringStartsWith('500 ', self::call($this->process()));
        self::assertSame('200 1', self::call($this->process()));
    }

    public function testACallThatComesBackIsLetInByAnotherProcess(): void
    {
        [$one, $other, $third] = [$this->process(true), $this->process(true), $this->process(true)];
        $meanwhile = [];
        SharedCounterActor::$meanwhile = [
            function () use ($other, $third, &$meanwhile): void {
                $meanwhile[] = self::call($other, chain: 'stranger');
                $meanwhile[] = self::call($other);
                $meanwhile[] = self::call($other, chain: 'mine');
                $meanwhile[] = self::call($third, chain: 'stranger');
            },
        ];

        self::call($one, chain: 'mine');

        self::assertSame(['503', '503', '200', '503'], array_map(static fn(string $answer): string => substr($answer, 0, 3), $meanwhile));
    }

    /** The outer call may give up waiting for the inner one, which then goes on alone. */
    public function testAnInnerCallKeepsTheActorWhenTheOuterOneHasEnded(): void
    {
        [$one, $other, $third] = [$this->process(true), $this->process(true), $this->process(true)];
        $inner = new \Fiber(static fn(): string => self::call($other, chain: 'mine'));
        SharedCounterActor::$meanwhile = [static fn() => $inner->start(), static fn(): mixed => \Fiber::suspend()];

        self::assertSame('200 1', self::call($one, chain: 'mine'));
        self::assertStringStartsWith('503 ', self::call($third, chain: 'stranger'));
        $inner->resume();
        self::assertStringStartsWith('200 ', self::call($third, chain: 'stranger'));
    }

    public function testATokenLetsNobodyInWithoutReentrancy(): void
    {
        [$one, $other] = [$this->process(), $this->process()];
        $meanwhile = [];
        SharedCounterActor::$meanwhile = [function () use ($one, $other, &$meanwhile): void {
            $meanwhile = [self::call($one, chain: 'mine'), self::call($other, chain: 'mine')];
        }];

        self::assertSame('200 1', self::call($one, chain: 'mine'));
        self::assertStringStartsWith('503 ', $meanwhile[0]);
        self::assertStringStartsWith('503 ', $meanwhile[1]);
    }

    public function testAProcessThatIsKilledFreesItsActor(): void
    {
        $stuck = $this->start('hang');
        $app = $this->process(sidecar: 'http://127.0.0.1:9');
        try {
            self::assertSame("running\n", fgets($stuck[1]));
            self::assertStringStartsWith('503 ', self::rest($app));
        } finally {
            proc_terminate($stuck[0], 9);
            proc_close($stuck[0]);
        }

        self::assertSame('200 null', self::rest($app));
    }

    public function testTheTokenOfADeadProcessLetsNobodyIn(): void
    {
        [$one, $other] = [$this->process(true), $this->process(true)];
        $left = [];
        SharedCounterActor::$meanwhile = [function () use (&$left): void {
            foreach (glob($this->directory() . '/[0-9]*') ?: [] as $path) {
                $left[$path] = (string) file_get_contents($path);
            }
        }];
        self::call($one, chain: 'dead');
        self::assertCount(1, $left);
        file_put_contents(array_key_first($left), current($left)); // as if the process had died before it could delete the file

        $meanwhile = '';
        SharedCounterActor::$meanwhile = [static function () use ($other, &$meanwhile): void {
            $meanwhile = self::call($other, chain: 'dead');
        }];
        self::assertSame('200 2', self::call($one));
        self::assertStringStartsWith('503 ', $meanwhile);
    }

    public function testManyProcessesNeverMeetInOneActor(): void
    {
        $processes = array_map(fn(): array => $this->start('meet', '1.5'), range(1, 4));
        $printed = [];
        foreach ($processes as [$process, $output]) {
            $printed = [...$printed, ...explode("\n", trim((string) stream_get_contents($output)))];
            proc_close($process);
        }
        $counts = array_count_values($printed);

        ksort($counts);
        self::assertSame([200, 503], array_keys($counts), 'some must get in, some must be refused, and nothing else may happen');
    }

    /** Apps on one machine may have actors of the same name. */
    public function testOnlyProcessesOfTheSameSidecarShareActors(): void
    {
        [$one, $same, $other] = array_map(
            fn(string $sidecar): DaprAppHandler => $this->process(sidecar: $sidecar),
            ['http://127.0.0.1:9', 'http://127.0.0.1:9', 'http://127.0.0.1:10'],
        );
        $meanwhile = [];
        SharedCounterActor::$meanwhile = [static function () use ($same, $other, &$meanwhile): void {
            $meanwhile = [self::rest($same), self::rest($other)];
        }];

        self::assertSame('200 null', self::rest($one));
        self::assertStringStartsWith('503 ', $meanwhile[0]);
        self::assertSame('200 null', $meanwhile[1]);
    }

    public function testAnActorKeptInMemoryIsNotDeactivatedWhileAnotherProcessUsesIt(): void
    {
        [$keeping, $other] = [$this->process(keepActive: true), $this->process()];
        self::call($keeping);
        SharedCounterActor::$meanwhile = [$keeping->deactivateActors(...)];

        self::assertSame('200 2', self::call($other));
        self::assertSame(0, SharedCounterActor::$goodbyes);
        self::assertSame('200 3', self::call($keeping));
        self::assertSame('200 4', self::call($this->process()));
    }

    public function testADeactivatedActorIsFreeForOtherProcesses(): void
    {
        $keeping = $this->process(keepActive: true);
        self::call($keeping);
        self::assertStringStartsWith('200', self::call($keeping, 'DELETE', ''));
        self::assertSame(1, SharedCounterActor::$goodbyes);
        self::assertSame('200 2', self::call($keeping));
        $keeping->deactivateActors();
        self::assertSame(2, SharedCounterActor::$goodbyes);

        self::assertSame('200 3', self::call($this->process()));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAForkedChildNeitherFreesNorKeepsTheActorsOfItsParent(): void
    {
        [$one, $other] = [$this->process(), $this->process()];
        $suspended = new \Fiber(static fn(): string => self::rest($one, 'first'));
        SharedCounterActor::$meanwhile = [static fn(): mixed => \Fiber::suspend()];
        $suspended->start();
        $lasting = 0;
        SharedCounterActor::$meanwhile = [static function () use (&$suspended, &$lasting): void {
            $ending = pcntl_fork();
            if ($ending === 0) {
                $suspended = null; // as at the end of a process: this ends the call of the parent in the memory of the child
                posix_kill((int) getmypid(), SIGKILL);
            }
            pcntl_waitpid($ending, $status);
            $lasting = pcntl_fork();
            if ($lasting === 0) {
                sleep(30);
                posix_kill((int) getmypid(), SIGKILL);
            }
        }];

        try {
            self::assertSame('200 null', self::rest($one, 'second'));
            self::assertStringStartsWith('503 ', self::rest($other, 'first'), 'still runs in the parent');
            self::assertSame('200 null', self::rest($other, 'second'), 'has ended, although the child still has the file');
        } finally {
            posix_kill($lasting, SIGKILL);
            pcntl_waitpid($lasting, $status);
        }
        $suspended?->resume();
        self::assertSame('200 null', self::rest($other, 'first'));
    }

    public function testActorsLeaveNoFilesBehind(): void
    {
        $app = $this->process();
        for ($i = 0; $i < 10; $i++) {
            self::rest($app, "actor-{$i}");
        }
        self::assertSame([], glob($this->directory() . '/[0-9]*'));

        // Files of processes that have died
        for ($gate = 0; $gate < 64; $gate++) {
            touch($this->directory() . "/{$gate}-left");
            touch($this->directory() . "/gate-{$gate}", time() - 3600);
        }
        for ($i = 0; $i < 270; $i++) { // these reach every gate
            self::rest($app, "actor-{$i}");
        }
        self::assertSame([], glob($this->directory() . '/[0-9]*'));
    }

    /** Somebody has emptied the folder for temporary files while calls ran. */
    public function testACallDoesNotDeleteTheFileOfALaterOne(): void
    {
        [$one, $two, $three] = [$this->process(), $this->process(), $this->process()];
        $first = new \Fiber(static fn(): string => self::rest($one));
        $second = new \Fiber(static fn(): string => self::rest($two));
        SharedCounterActor::$meanwhile = [static fn(): mixed => \Fiber::suspend(), static fn(): mixed => \Fiber::suspend()];
        $first->start();
        array_map(unlink(...), glob($this->directory() . '/[0-9]*') ?: []);
        $second->start();
        $first->resume();

        self::assertStringStartsWith('503 ', self::rest($three));
        $second->resume();
        self::assertSame('200 null', self::rest($three));
    }

    /** Kubernetes creates an `emptyDir` with these permissions. */
    public function testTheFolderAboveMayBeWritableForOthers(): void
    {
        $above = "{$this->temporary}/shared";
        mkdir($above);
        chmod($above, 0o777);
        [$process, $output] = $this->start('meet', temporary: $above);

        self::assertSame("200\n", stream_get_contents($output));
        proc_close($process);
    }

    /** @return iterable<string, array{Closure(string): void}> */
    public static function untrustedDirectories(): iterable
    {
        yield 'a file' => [static fn(string $path): bool => touch($path)];
        yield 'others can write' => [static fn(string $path): bool => mkdir($path) && chmod($path, 0o777)];
        yield 'a link' => [static fn(string $path): bool => symlink(__DIR__, $path)];
        yield 'nobody can write' => [static fn(string $path): bool => mkdir($path, 0o500)];
    }

    /** @param Closure(string): void $create */
    #[DataProvider('untrustedDirectories')]
    public function testWithoutASafePlaceForTheLocksNoCallRuns(Closure $create): void
    {
        $app = $this->process();
        self::call($app); // so that the app has seen the directory in order before
        $directory = $this->directory();
        rename($directory, "{$directory}.moved");
        $create($directory);
        try {
            self::assertStringStartsWith('500 ', self::call($app));
            self::assertStringContainsString("Cannot lock actors in '{$directory}'", $this->logger->errors()[0][2]['message']);
        } finally {
            is_dir($directory) && !is_link($directory) ? rmdir($directory) : unlink($directory);
            rename("{$directory}.moved", $directory);
        }
        self::assertSame('200 2', self::call($app));
    }

    private function directory(): string
    {
        return (glob("{$this->temporary}/dapr-actor-locks-*") ?: [''])[0];
    }

    /**
     * Starts an app in a process of its own.
     *
     * @return array{resource, resource} the process and its output
     */
    private function start(string $method, string $seconds = '0', ?string $temporary = null): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Fixtures/locked-actor.php', $method, $seconds],
            [['null'], ['pipe', 'w'], ['null']],
            $pipes,
            env_vars: ['TMPDIR' => $temporary ?? $this->temporary] + getenv(),
        );
        self::assertIsResource($process);

        return [$process, $pipes[1]];
    }

    private function process(bool $isReentrant = false, bool $keepActive = false, ?string $sidecar = null): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->daprClient($sidecar === null ? $this->sidecar->client() : DaprClient::create(new SidecarConfig($sidecar)))
            ->logger($this->logger)
            ->actors(new ActorConfig(
                ['Shared' => SharedCounterActor::class],
                reentrantConfig: $isReentrant ? new ReentrantConfig() : null,
                keepActive: $keepActive,
            ))
            ->build();
    }

    /** A call that needs no sidecar. */
    private static function rest(DaprAppHandler $app, string $id = 'a'): string
    {
        return self::call($app, path: '/method/rest', id: $id);
    }

    private static function call(DaprAppHandler $app, string $method = 'PUT', string $path = '/method/add', string $id = 'a', ?string $chain = null): string
    {
        $answer = $app->handle(new ServerRequest(
            $method,
            "/actors/Shared/{$id}{$path}",
            $chain === null ? [] : ['Dapr-Reentrancy-Id' => $chain],
            $path === '/method/add' ? '1' : null,
        ));

        return trim("{$answer->getStatusCode()} {$answer->getBody()}");
    }
}
