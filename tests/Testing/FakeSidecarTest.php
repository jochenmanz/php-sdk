<?php

declare(strict_types=1);

namespace Dapr\Tests\Testing;

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\StateTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\PublishedEvent;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

final class FakeTallyState
{
    /** @var list<string> */
    public array $names = [];
    public int $count = 0;
}

#[ActorInterface]
interface FakeTally
{
    public function add(string $name): int;

    public function clear(): void;

    public function replace(int $count): void;

    public function count(): int;
}

final class FakeTallyActor extends Actor implements FakeTally
{
    #[\Override]
    public function add(string $name): int
    {
        $this->state(FakeTallyState::class)->names = [...$this->state(FakeTallyState::class)->names, $name];
        $this->state(FakeTallyState::class)->count = count($this->state(FakeTallyState::class)->names);

        return $name === '' ? throw new InvalidArgumentException('no name') : $this->state(FakeTallyState::class)->count;
    }

    #[\Override]
    public function clear(): void
    {
        unset($this->state(FakeTallyState::class)->names, $this->state(FakeTallyState::class)->count);
    }

    #[\Override]
    public function replace(int $count): void
    {
        unset($this->state(FakeTallyState::class)->names);
        $this->state(FakeTallyState::class)->count = $count;
    }

    #[\Override]
    public function count(): int
    {
        return $this->state(FakeTallyState::class)->count;
    }
}

class FakeSidecarTest extends TestCase
{
    public function testStateIsKeptPerStoreWithEtags(): void
    {
        $state = new FakeSidecar()->client()->state;
        $state->save('store', new StateItem('a/b', ['n' => 1.5, 'empty' => new stdClass()]), new StateItem('null', null));

        $item = $state->get('store', 'a/b');
        self::assertSame(['n' => 1.5, 'empty' => []], $item->value);
        self::assertNotNull($item->etag);
        self::assertNull($state->get('other', 'a/b')->value);

        $state->save('store', new StateItem('a/b', 2, etag: $item->etag));
        self::assertSame(2, $state->get('store', 'a/b', as: 'int')->value);

        $items = $state->getBulk('store', ['a/b', 'null', 'none']);
        self::assertSame([true, true, false], array_values(array_map(static fn($i): bool => $i->found, $items)));

        $state->delete('store', 'a/b', 'none');
        self::assertNull($state->get('store', 'a/b')->value);
    }

    public function testAStaleEtagIsRefusedAsTheSidecarRefusesIt(): void
    {
        $state = new FakeSidecar()->client()->state;
        $state->save('store', new StateItem('key', 1));

        foreach ([
            static fn() => $state->save('store', new StateItem('key', 2, etag: 'stale')),
            static fn() => $state->save('store', new StateItem('none', 2, etag: 'stale')),
            static fn() => $state->save('store', new StateItem('key', 2, Consistency::StrongFirstWrite)),
            static fn() => $state->delete('store', new StateItem('key', null, etag: 'stale')),
        ] as $write) {
            try {
                $write();
                self::fail('The write must be rejected');
            } catch (EtagConflict $conflict) {
                self::assertSame(409, $conflict->getStatusCode());
            }
        }
        self::assertSame(1, $state->get('store', 'key', as: 'int')->value);
    }

    public function testATransactionWritesEverythingOrNothing(): void
    {
        $state = new FakeSidecar()->client()->state;
        $state->save('store', new StateItem('old', 1));
        $state->transaction('store', [
            StateTransactionRequest::upsert('new', 1),
            StateTransactionRequest::delete('old'),
        ]);
        self::assertSame(1, $state->get('store', 'new', as: 'int')->value);
        self::assertNull($state->get('store', 'old')->value);

        try {
            $state->transaction('store', [
                StateTransactionRequest::upsert('other', 1),
                StateTransactionRequest::upsert('new', 2, etag: 'stale'),
            ]);
            self::fail('The transaction must be rejected');
        } catch (DaprException $refused) {
            self::assertSame(500, $refused->getStatusCode());
        }
        self::assertNull($state->get('store', 'other')->value);

        // The event of an outbox is published, not stored, and the rest is
        $state->transaction('store', [
            StateTransactionRequest::outboxEvent('order', 'placed'),
            StateTransactionRequest::upsert('order', 'saved'),
            StateTransactionRequest::upsert('stock', 3),
        ]);
        self::assertSame(['saved', 3], [$state->get('store', 'order')->value, $state->get('store', 'stock')->value]);
        try {
            $state->transaction('store', [StateTransactionRequest::delete('stock', etag: 'stale')]);
            self::fail('The transaction must be rejected');
        } catch (DaprException) {
            self::assertSame(3, $state->get('store', 'stock')->value);
        }

        // Dapr compares every ETag with the state before the transaction
        $etag = (string) $state->get('store', 'new')->etag;
        $state->transaction('store', [
            StateTransactionRequest::upsert('new', 2, etag: $etag),
            StateTransactionRequest::upsert('new', 3, etag: $etag),
        ]);
        self::assertSame(3, $state->get('store', 'new', as: 'int')->value);
    }

    public function testAHostedActorKeepsItsStateBetweenCalls(): void
    {
        $app = new DaprAppBuilder()
            ->actors(['Tally' => FakeTallyActor::class])
            ->daprClient(new FakeSidecar()->client())
            ->logger(new NullLogger())
            ->build();
        $call = static fn(string $id, string $method, string|int|null $name = null): string => (string) $app->handle(
            new ServerRequest('PUT', "/actors/Tally/{$id}/method/{$method}", body: json_encode($name)),
        )->getBody();

        self::assertSame('1', $call('a', 'add', 'x'));
        self::assertSame('2', $call('a', 'add', 'y'));
        self::assertSame('1', $call('b', 'add', 'x'), 'each actor has its own state');
        $call('a', 'add', '');
        self::assertSame('3', $call('a', 'add', 'z'), 'a failed call saves nothing');
        $call('a', 'clear');
        self::assertSame('1', $call('a', 'add', 'x'));
        $call('a', 'replace', 7);
        self::assertSame('7', $call('a', 'count'), 'one key is deleted and another one written');
    }

    public function testPublishedEventsAreRecorded(): void
    {
        $sidecar = new FakeSidecar();
        $pubsub = $sidecar->client()->pubsub;
        $pubsub->publish('bus', 'orders', ['id' => 1], ['ttlInSeconds' => 5]);
        $pubsub->publish('bus', 'logs', 'plain', contentType: 'text/plain');
        $pubsub->publish('bus', 'audit', ['id' => 4], contentType: 'application/vnd.shop+JSON');
        self::assertSame([], $pubsub->publishBulk('bus', 'orders', [['id' => 2], ['id' => 3]])->failedMessages);

        self::assertEquals(
            [
                new PublishedEvent('bus', 'orders', ['id' => 1], metadata: ['ttlInSeconds' => 5]),
                new PublishedEvent('bus', 'orders', ['id' => 2]),
                new PublishedEvent('bus', 'orders', ['id' => 3]),
            ],
            $sidecar->published('orders'),
        );
        self::assertSame('plain', $sidecar->published()[1]->data);
        self::assertSame(['id' => 4], $sidecar->published('audit')[0]->data);
    }

    public function testPublishedCloudEventsAreRecordedAsTheyAreSent(): void
    {
        $sidecar = new FakeSidecar();
        $attributes = ['id' => 'e', 'source' => 's', 'specversion' => '1.0', 'type' => 't', 'data' => ['id' => 1]];
        $event = \Dapr\PubSub\CloudEvent::fromArray($attributes);
        $sidecar->client()->pubsub->publish('bus', 'orders', $event);
        $sidecar->client()->pubsub->publishBulk('bus', 'orders', [$event]);

        $expected = new PublishedEvent('bus', 'orders', $attributes, 'application/cloudevents+json');
        self::assertEquals([$expected, $expected], $sidecar->published());
    }

    public function testABulkEntryThatIsPublishedAgainKeepsItsMetadata(): void
    {
        $sidecar = new FakeSidecar()->respondOnce('POST', '/v1.0/publish/bulk/bus/orders', new Response(
            500,
            body: '{"failedEntries":[{"entryId":"a","error":"full"}]}',
        ));
        $pubsub = $sidecar->client()->pubsub;
        $entry = ['entryId' => 'a', 'event' => ['id' => 1], 'metadata' => ['ttlInSeconds' => 5]];

        [$failed] = $pubsub->publishBulk('bus', 'orders', [$entry])->failedMessages;
        $pubsub->publishBulk('bus', 'orders', [$failed->originalMessage]);

        self::assertEquals(
            [new PublishedEvent('bus', 'orders', ['id' => 1], metadata: ['ttlInSeconds' => '5'])],
            $sidecar->published(),
        );
    }

    public function testInvokedMethodsAnswerWhatTheTestSet(): void
    {
        $sidecar = new FakeSidecar()
            ->respondToInvoke('billing', 'total', ['amount' => 5])
            ->respondToInvoke('billing', 'echo', static fn(RecordedRequest $request): mixed => $request->json())
            ->respondToInvoke('billing', 'moved', new Response(302), httpMethod: 'get')
            ->respondToInvoke('billing', 'broken', new Response(422, [], 'no such order'))
            ->respondToInvoke('billing', 'down', new SidecarUnavailable('down'));
        $invoke = $sidecar->client()->invoke;

        // The body of a set response is readable by every call
        self::assertSame(['amount' => 5], $invoke->invoke('billing', 'total'));
        self::assertSame(['amount' => 5], $invoke->invoke('billing', 'total'));
        self::assertSame(['id' => 7], $invoke->invoke('billing', 'echo', ['id' => 7]));
        self::assertSame(302, $invoke->invokeMethod('billing', 'moved', httpMethod: 'GET')->getStatusCode());
        self::assertSame('/v1.0/invoke/billing/method/echo', $sidecar->requests[2]->path);

        try {
            $invoke->invoke('billing', 'broken');
            self::fail('Error status must fail the call');
        } catch (DaprException $failure) {
            self::assertSame(422, $failure->getStatusCode());
        }
        $this->expectException(SidecarUnavailable::class);
        $invoke->invoke('billing', 'down');
    }

    public function testAnAnswerCanServeOneCallOnly(): void
    {
        $sidecar = new FakeSidecar()
            ->respondOnce('POST', '/v1.0/state/store', new Response(409))
            ->respondOnce('POST', '/v1.0/state/store', new SidecarUnavailable('down'));
        $state = $sidecar->client()->state;

        $failures = [];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $state->save('store', new StateItem('key', $attempt));
            } catch (DaprException $failure) {
                $failures[] = $failure::class;
            }
        }

        self::assertSame([EtagConflict::class, SidecarUnavailable::class], $failures);
        self::assertSame(3, $state->get('store', 'key', as: 'int')->value);
    }

    #[TestWith(['v1.0/secrets/vault/db'])]
    #[TestWith(['/v1.0/secrets/vault/db?metadata.version=2'])]
    public function testAnAnswerForAPathThatNoCallHasIsRefused(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FakeSidecar()->respond('GET', $path, []);
    }

    public function testOtherApisAnswerWithRespondAndFailLoudlyWithoutIt(): void
    {
        $sidecar = new FakeSidecar()
            ->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x'])
            ->respond('DELETE', '/v1.0/jobs/nightly', null);
        $client = $sidecar->client();

        self::assertSame(['password' => 'x'], $client->secret->get('vault', 'db'));
        $client->jobs->delete('nightly');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("respond('GET', '/v1.0/secrets/vault/other'");
        $client->secret->get('vault', 'other');
    }
}
