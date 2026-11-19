<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Cache\FileCache;
use Dapr\Exceptions\DaprThrowable;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/DaprTests.php';

final class PendingDeleteState extends ActorState
{
    public string $state = 'initial';
    public ?string $note;
    public ?DateTimeImmutable $at = null;
}

/**
 * An `unset()` queues a delete that the sidecar only applies at commit. Until then the sidecar still holds the old
 * value, so reads in the same turn must answer from the pending delete, and the cache flushed after the commit must not
 * carry the old value into the next activation.
 */
final class ActorPendingDeleteTest extends DaprTests
{
    private const string STATE_NAME = 'pending-delete-state';

    private ActorReference $reference;
    private FakeActorSidecar $sidecar;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->reference = new ActorReference('pending-' . bin2hex(random_bytes(6)), 'PendingDeleteActor');
        $this->sidecar = new FakeActorSidecar();
    }

    #[\Override]
    public function tearDown(): void
    {
        new FileCache($this->reference, self::STATE_NAME)->clearActor(
            $this->reference->getActorType(),
            $this->reference->getActorId(),
        );
        // clearActor() keeps the actor type's directory; it holds only this test's actors.
        $typeDirectory = sys_get_temp_dir() . '/actor-cache/' . hash('sha256', $this->reference->getActorType());
        if (is_dir($typeDirectory) && scandir($typeDirectory) === ['.', '..']) {
            rmdir($typeDirectory);
        }
        parent::tearDown();
    }

    public function testPendingDeleteAnswersReadsAndStaysDeletedForAFreshActivation(): void
    {
        $this->sidecar->store = ['state' => 'remote', 'note' => 'remote note'];
        $state = $this->activate();
        self::assertSame('remote', $state->state);
        self::assertSame('remote note', $state->note);

        unset($state->state, $state->note);

        // An absent key reads as its declared default, or null without one, exactly as a key the sidecar never held.
        self::assertSame('initial', $state->state);
        self::assertTrue(isset($state->state));
        self::assertNull($state->note);
        self::assertFalse(isset($state->note));
        self::assertSame(['state', 'note'], $this->sidecar->reads, 'no read may fetch the value the delete replaces');

        $state->saveState();

        self::assertSame([], $this->sidecar->store);
        $cache = $this->freshCache();
        self::assertFalse($cache->hasKey('state'), 'the flushed cache must not keep the deleted value');
        self::assertFalse($cache->hasKey('note'));

        $next = $this->activate();
        self::assertSame('initial', $next->state);
        self::assertNull($next->note);
        self::assertSame(['state', 'note', 'state', 'note'], $this->sidecar->reads);
    }

    public function testDeleteWithoutAnEarlierReadNeverFetchesTheOldValue(): void
    {
        $this->sidecar->store = ['state' => 'remote'];
        $state = $this->activate();

        unset($state->state);
        self::assertTrue(isset($state->state));
        self::assertSame('initial', $state->state);
        $state->saveState();

        self::assertSame([], $this->sidecar->reads);
        self::assertFalse($this->freshCache()->hasKey('state'));
        self::assertSame('initial', $this->activate()->state);
        self::assertSame(['state'], $this->sidecar->reads);
    }

    public function testIssetOnAnUndeclaredPropertyDoesNotReadTheSidecar(): void
    {
        $this->sidecar->store = ['removed' => 'old value'];
        $state = $this->activate();

        try {
            isset($state->removed);
            self::fail('An undeclared property must fail before fetching its value');
        } catch (\ReflectionException) {
            self::assertSame([], $this->sidecar->reads);
        }
    }

    public function testRollBackDiscardsThePendingDeleteAndReadsTheCommittedValue(): void
    {
        $this->sidecar->store = ['state' => 'remote'];
        $state = $this->activate();
        unset($state->state);
        self::assertSame('initial', $state->state);

        $state->rollBack();

        self::assertSame('remote', $state->state);
        $state->saveState();
        self::assertSame(0, $this->sidecar->commits, 'a rolled back delete is never sent');
        self::assertSame(['state' => 'remote'], $this->sidecar->store);
    }

    public function testWriteAfterUnsetIsReadAndPersisted(): void
    {
        $this->sidecar->store = ['state' => 'remote', 'at' => '2020-01-01T00:00:00+00:00'];
        $state = $this->activate();

        unset($state->state, $state->at);
        $state->state = 'replacement';
        $state->at = new DateTimeImmutable('2026-11-19T10:00:00+00:00');

        self::assertSame('replacement', $state->state);
        self::assertTrue(isset($state->at));
        self::assertEquals(new DateTimeImmutable('2026-11-19T10:00:00+00:00'), $state->at);
        $state->saveState();

        self::assertSame([], $this->sidecar->reads);
        self::assertSame('replacement', $this->sidecar->store['state']);
        self::assertArrayHasKey('at', $this->sidecar->store);
        $next = $this->activate();
        self::assertSame('replacement', $next->state);
        self::assertEquals(new DateTimeImmutable('2026-11-19T10:00:00+00:00'), $next->at);
        self::assertSame([], $this->sidecar->reads, 'the fresh activation reads the committed write from the cache');
    }

    public function testFailedCommitKeepsThePendingDeleteForTheRetry(): void
    {
        $previousTurn = $this->activate();
        $previousTurn->state = 'remote';
        $previousTurn->saveState();
        self::assertSame('remote', $this->freshCache()->getKey('state'));

        $state = $this->activate();
        unset($state->state);
        $this->sidecar->rejectCommits = 1;

        $rejected = null;
        try {
            $state->saveState();
        } catch (DaprThrowable $failure) {
            $rejected = $failure;
        }
        self::assertNotNull($rejected, 'the sidecar rejected the commit');

        self::assertSame(['state' => 'remote'], $this->sidecar->store);
        self::assertSame('initial', $state->state);
        $cache = $this->freshCache();
        self::assertTrue($cache->hasKey('state'), 'a rejected delete leaves the cache intact');
        self::assertSame('remote', $cache->getKey('state'));

        $state->saveState();

        self::assertSame([], $this->sidecar->store);
        self::assertSame([], $this->sidecar->reads);
        self::assertFalse($this->freshCache()->hasKey('state'), 'an acknowledged delete evicts the persisted value');
        self::assertSame('initial', $this->activate()->state);
    }

    private function activate(): PendingDeleteState
    {
        $state = new PendingDeleteState($this->getNewActorHandler($this->sidecar->client()), new NullLogger());
        $state->init($this->reference, $this->freshCache());

        return $state;
    }

    private function freshCache(): FileCache
    {
        return new FileCache($this->reference, self::STATE_NAME);
    }
}

/** Holds one actor's state the way the sidecar does: reads see only committed transactions. */
final class FakeActorSidecar
{
    /** @var array<string, mixed> */
    public array $store = [];

    /** @var list<string> Keys read through the state API, in order */
    public array $reads = [];

    public int $commits = 0;

    /** Number of upcoming commits answered with a server error. */
    public int $rejectCommits = 0;

    public function client(): Client
    {
        return new Client(['handler' => fn(RequestInterface $request) => Create::promiseFor($this->handle($request))]);
    }

    private function handle(RequestInterface $request): Response
    {
        if (!preg_match('#^/v1\.0/actors/[^/]+/[^/]+/state(?:/(.+))?$#', $request->getUri()->getPath(), $match)) {
            return new Response(404);
        }

        $key = array_key_exists(1, $match) ? rawurldecode($match[1]) : null;
        if ($request->getMethod() === 'GET' && $key !== null) {
            $this->reads[] = $key;

            return array_key_exists($key, $this->store)
                ? new Response(200, body: json_encode($this->store[$key]))
                : new Response(204);
        }

        if ($request->getMethod() !== 'POST' || $key !== null) {
            return new Response(405);
        }
        if ($this->rejectCommits > 0) {
            $this->rejectCommits--;

            return new Response(500, body: '{"errorCode":"ERR_ACTOR_STATE_TRANSACTION_SAVE"}');
        }

        $this->commits++;
        foreach (json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR) as $operation) {
            $key = $operation['request']['key'];
            if ($operation['operation'] === 'delete') {
                unset($this->store[$key]);
                continue;
            }
            $this->store[$key] = $operation['request']['value'];
        }

        return new Response(204);
    }
}
