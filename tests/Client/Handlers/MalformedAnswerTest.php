<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An answer that the SDK cannot read raises a DaprException, never a `TypeError` or a `JsonException`, and is never taken
 * for "nothing there".
 */
final class MalformedAnswerTest extends TestCase
{
    /** @return iterable<string, array{Closure(DaprClient): mixed, list<string>}> call and bodies */
    public static function answers(): iterable
    {
        $actor = new ActorReference('id', 'Actor');
        $times = '"createdAt":"2026-01-01T00:00:00Z","lastUpdatedAt":"2026-01-01T00:00:00Z"';

        yield 'state' => [static fn(DaprClient $dapr) => $dapr->state->get('s', 'a'), ['not json']];
        yield 'state in bulk' => [
            static fn(DaprClient $dapr) => $dapr->state->getBulk('s', ['a']),
            ['{', '[{"data":1}]', '[{"key":"a","data":1,"etag":{"v":1}}]'],
        ];
        yield 'state query' => [
            static fn(DaprClient $dapr) => $dapr->state->query('s', []),
            ['{"results":"none"}', '{"results":[{"key":5}]}', '{"results":[{"key":"k","etag":true}]}'],
        ];
        yield 'actor method' => [static fn(DaprClient $dapr) => $dapr->actor->invoke($actor, 'm'), ['not json']];
        yield 'actor state' => [static fn(DaprClient $dapr) => $dapr->actor->getStates($actor, ['key']), ['not json']];
        yield 'reminder' => [
            static fn(DaprClient $dapr) => $dapr->actor->getReminder($actor, 'r'),
            ['5', '{"dueTime":5}', '{"dueTime":"zzz"}', '{"dueTime":"1s","period":"Pxx"}'],
        ];
        yield 'timers' => [
            static fn(DaprClient $dapr) => $dapr->actor->listTimers($actor),
            ['"timers"', '{"timers":[{"dueTime":"1s"}]}', '{"timers":[{"name":"a","dueTime":"soon"}]}'],
        ];
        yield 'secret' => [static fn(DaprClient $dapr) => $dapr->secret->get('s', 'k'), ['not json', '5', '{"key":{"nested":1}}']];
        yield 'secrets in bulk' => [static fn(DaprClient $dapr) => $dapr->secret->getBulk('s'), ['"text"', '{"a":{"b":1}}']];
        yield 'invoked app' => [static fn(DaprClient $dapr) => $dapr->invoke->invoke('orders', 'create'), ['{oops']];
        yield 'configuration' => [static fn(DaprClient $dapr) => $dapr->configuration->get('s', ['k']), ['', '{', '"text"']];
        yield 'configuration subscription' => [static fn(DaprClient $dapr) => $dapr->configuration->subscribe('s'), ['{']];
        yield 'lock' => [
            static fn(DaprClient $dapr) => $dapr->lock->lock('s', 'r', 'o', 5),
            ['123', '{"success":"true"}', '[{"success":true}]'],
        ];
        yield 'unlock' => [static fn(DaprClient $dapr) => $dapr->lock->unlock('s', 'r', 'o'), ['null', '"text"']];
        yield 'job' => [static fn(DaprClient $dapr) => $dapr->jobs->get('job'), ['not json', '5']];
        yield 'conversation' => [static fn(DaprClient $dapr) => $dapr->conversation->converse('llm', [['messages' => []]]), ['not json', '5']];
        yield 'bulk publish' => [
            static fn(DaprClient $dapr) => $dapr->pubsub->publishBulk('p', 't', [['a' => 1]]),
            ['"ok"', '{"failedEntries":"bad"}', '{"failedEntries":["x"]}', '{"failedEntries":[{"entryId":5}]}'],
        ];
        yield 'metadata' => [
            static fn(DaprClient $dapr) => $dapr->metadata->get(),
            ['not json', '{"id":5}', '{"actors":[{"count":1}]}', '{"actors":[{"type":"a","count":"5"}]}', '{"components":[{"name":"a"}]}'],
        ];
        yield 'workflow start' => [static fn(DaprClient $dapr) => $dapr->workflow->schedule('wf'), ['{}']];
        yield 'workflow state' => [
            static fn(DaprClient $dapr) => $dapr->workflow->getState('i'),
            [
                'not json',
                '{"instanceID":"i"}',
                '{"instanceID":"i","runtimeStatus":"RUNNING","workflowName":5,' . $times . '}',
                '{"instanceID":"i","runtimeStatus":"RUNNING"}', // not to be read as 1970
                '{"instanceID":"i","runtimeStatus":"RUNNING","createdAt":"nonsense","lastUpdatedAt":"2026-01-01T00:00:00Z"}',
            ],
        ];
        yield 'search index' => [
            static fn(DaprClient $dapr) => $dapr->search->getIndex('s', 'i'),
            ['5', '{"index":5}', '{"documentCount":"many"}', '{"properties":{"engine":1}}', '{"properties":"none"}'],
        ];
        yield 'search indexes' => [static fn(DaprClient $dapr) => $dapr->search->listIndexes('s'), ['{"indexes":"a"}', '{"indexes":[1]}']];
        yield 'search' => [
            static fn(DaprClient $dapr) => $dapr->search->search('s', 'i'),
            [
                '{"hits":{"document":{}}}',
                '{"hits":["one"]}',
                '{"hits":[{"score":"high"}]}',
                '{"hits":[{"document":{"id":1}}]}',
                '{"hits":[{"document":{"content":"***"}}]}',
                '{"totalHits":true}',
                '{"continuationToken":7}',
            ],
        ];
        yield 'search write' => [
            static fn(DaprClient $dapr) => $dapr->search->deleteDocuments('s', 'i', ['a']),
            ['{"ack":1}', '{"failedItems":[{"error":"no"}]}', '{"failedItems":[{"error":{"code":"3"}}]}'],
        ];
        yield 'vector collection' => [static fn(DaprClient $dapr) => $dapr->vector->getCollection('s', 'c'), ['{"dimensions":"2"}']];
        yield 'vectors' => [
            static fn(DaprClient $dapr) => $dapr->vector->getVectors('s', 'c', ['x']),
            [
                '{"records":[{"payload":"***"}]}',
                '{"records":[{"payload":5}]}',
                '{"records":[{"values":["one"]}]}',
                '{"records":[{"values":5}]}',
                '{"records":[{"metadata":"none"}]}',
            ],
        ];
        yield 'vector queries' => [
            static fn(DaprClient $dapr) => $dapr->vector->batchQueryVectors('s', 'c', [[]]),
            ['{"results":[{"error":"no"}]}', '{"results":[{"response":{"matches":[{"score":[]}]}}]}'],
        ];
    }

    /**
     * @param Closure(DaprClient): mixed $call
     * @param list<string> $bodies
     */
    #[DataProvider('answers')]
    public function testAnAnswerOfTheWrongShapeIsRefusedAndKept(Closure $call, array $bodies): void
    {
        foreach ($bodies as $body) {
            $once = new NoSeekStream(Utils::streamFor($body)); // as an answer from the network
            $dapr = DaprClient::over(new MockTransport([new Response(200, ['Content-Type' => 'application/json'], $once)]));

            try {
                $call($dapr);
                self::fail("Not refused: {$body}");
            } catch (MalformedResponse $malformed) {
                self::assertSame([200, $body], [$malformed->getStatusCode(), $malformed->getResponseBody()]);
            }
        }
    }

    public function testAnErrorOfTheSidecarIsNeverReadAsNothing(): void
    {
        $calls = [
            'state' => static fn(DaprClient $dapr) => $dapr->state->get('s', 'k'),
            'secret' => static fn(DaprClient $dapr) => $dapr->secret->get('s', 'k'),
            'job' => static fn(DaprClient $dapr) => $dapr->jobs->get('missing'),
            'reminder' => static fn(DaprClient $dapr) => $dapr->actor->getReminder(new ActorReference('id', 'T'), 'r'),
            'configuration' => static fn(DaprClient $dapr) => $dapr->configuration->get('s'),
            'configuration unsubscribe' => static fn(DaprClient $dapr) => $dapr->configuration->unsubscribe('s', 'id'),
            'lock' => static fn(DaprClient $dapr) => $dapr->lock->lock('s', 'r', 'o', 5),
            'unlock' => static fn(DaprClient $dapr) => $dapr->lock->unlock('s', 'r', 'o'),
            'publish' => static fn(DaprClient $dapr) => $dapr->pubsub->publish('p', 't', 1),
            'binding' => static fn(DaprClient $dapr) => $dapr->binding->send('b', 'get'),
            'search' => static fn(DaprClient $dapr) => $dapr->search->search('s', 'i'),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call(DaprClient::over(new MockTransport([new Response(404, [], '{"errorCode":"ERR_X","message":"no route"}')])));
                self::fail("The error got lost: {$name}");
            } catch (DaprException $failure) {
                self::assertSame([404, 'ERR_X'], [$failure->getStatusCode(), $failure->getDaprErrorCode()]);
            }
        }
    }
}
