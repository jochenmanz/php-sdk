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
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class SharedCount
{
    public int $count = 0;
}

#[ActorInterface]
interface SharedCounter
{
    public function add(int $amount): int;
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
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/stuck-actor.php'], [['null'], ['pipe', 'w'], ['null']], $pipes, env_vars: [
            'TMPDIR' => $this->temporary,
        ] + getenv());
        self::assertIsResource($process);
        self::assertSame("running\n", fgets($pipes[1]));
        $app = $this->process();
        self::assertStringStartsWith('503 ', self::call($app, id: 'stuck'));

        proc_terminate($process, 9);
        proc_close($process);

        self::assertSame('200 1', self::call($app, id: 'stuck'));
    }

    public function testActorsLeaveNoFilesBehind(): void
    {
        $count = fn(): int => count(glob("{$this->temporary}/dapr-actor-locks-*/*") ?: []);
        $app = $this->process();
        self::call($app, id: 'first');
        $before = $count();
        for ($i = 0; $i < 300; $i++) {
            self::call($app, id: "actor-{$i}");
        }

        self::assertLessThanOrEqual($before + 64, $count());
    }

    public function testWithoutAPlaceForTheLocksNoCallRuns(): void
    {
        $directory = (glob("{$this->temporary}/dapr-actor-locks-*") ?: [''])[0];
        self::call($this->process());
        $directory = (glob("{$this->temporary}/dapr-actor-locks-*") ?: [''])[0];
        rename($directory, "{$directory}.moved");
        touch($directory);
        try {
            self::assertStringStartsWith('500 ', self::call($this->process()));
            self::assertStringContainsString('sys_temp_dir', implode("\n", array_map(
                static fn(array $record): string => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                $this->logger->records,
            )));
        } finally {
            unlink($directory);
            rename("{$directory}.moved", $directory);
        }
    }

    private function process(bool $isReentrant = false): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->daprClient($this->sidecar->client())
            ->logger($this->logger)
            ->actors(new ActorConfig(
                ['Shared' => SharedCounterActor::class],
                reentrantConfig: $isReentrant ? new ReentrantConfig() : null,
            ))
            ->build();
    }

    private static function call(DaprAppHandler $app, string $method = 'PUT', string $path = '/method/add', string $id = 'a', ?string $chain = null): string
    {
        $answer = $app->handle(new ServerRequest(
            $method,
            "/actors/Shared/{$id}{$path}",
            $chain === null ? [] : ['Dapr-Reentrancy-Id' => $chain],
            $method === 'PUT' ? '1' : null,
        ));

        return trim("{$answer->getStatusCode()} {$answer->getBody()}");
    }
}
