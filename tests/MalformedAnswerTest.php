<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Client\DaprClient;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\MalformedResponse;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/DaprTests.php';

/**
 * A success answer whose fields have the wrong type is a `MalformedResponse`, never a bare `TypeError` or a date
 * parser's exception.
 */
final class MalformedAnswerTest extends DaprTests
{
    /** @return iterable<string, array{string, Closure(DaprClient): mixed}> */
    public static function answers(): iterable
    {
        $workflow = static fn(DaprClient $client): mixed => $client->workflow->getWorkflowState('i');
        $times = '"createdAt":"2026-01-01T00:00:00Z","lastUpdatedAt":"2026-01-01T00:00:00Z"';
        yield 'workflow with an unreadable time' => [
            '{"instanceID":"i","runtimeStatus":"RUNNING","createdAt":"nonsense","lastUpdatedAt":"2026-01-01T00:00:00Z"}',
            $workflow,
        ];
        yield 'workflow without a time' => ['{"instanceID":"i","runtimeStatus":"RUNNING"}', $workflow];
        yield 'workflow with a numeric name' => [
            '{"instanceID":"i","runtimeStatus":"RUNNING","workflowName":5,' . $times . '}',
            $workflow,
        ];

        $metadata = static fn(DaprClient $client): mixed => $client->metadata->get();
        yield 'metadata with a numeric id' => ['{"id":5}', $metadata];
        yield 'metadata with a textual actor count' => ['{"actors":[{"type":"a","count":"5"}]}', $metadata];
        yield 'metadata with a scalar extended' => ['{"extended":"x"}', $metadata];
        yield 'metadata with a numeric version' => ['{"components":[{"name":"a","type":"b","version":1}]}', $metadata];

        $query = static fn(DaprClient $client): mixed => $client->state->query('store', []);
        yield 'state query with a numeric key' => ['{"results":[{"key":5}]}', $query];
        yield 'state query with a boolean etag' => ['{"results":[{"key":"k","etag":true}]}', $query];
        yield 'state query with a listed error' => ['{"results":[{"key":"k","error":[]}]}', $query];

        $bulk = static fn(DaprClient $client): mixed => $client->pubsub->publishBulk('pubsub', 'topic', [['a' => 1]]);
        yield 'bulk publish with a numeric entry id' => ['{"failedEntries":[{"entryId":5}]}', $bulk];
        yield 'bulk publish with a listed error' => ['{"failedEntries":[{"entryId":"a","error":[]}]}', $bulk];

        $reminder = static fn(DaprClient $client): mixed => $client->actor->getActorReminder(
            new ActorReference('id', 'Actor'),
            'r',
        );
        yield 'reminder with a numeric due time' => ['{"dueTime":5}', $reminder];
        yield 'reminder with an unreadable due time' => ['{"dueTime":"zzz"}', $reminder];
        yield 'reminder with an unreadable period' => ['{"dueTime":"1s","period":"Pxx"}', $reminder];
        yield 'reminder with textual repetitions' => ['{"dueTime":"1s","repetitions":"3"}', $reminder];
    }

    /** @param Closure(DaprClient): mixed $call */
    #[DataProvider('answers')]
    public function testAnAnswerWithAFieldOfTheWrongTypeIsMalformed(string $body, Closure $call): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: $body)]);

        try {
            $call(DaprClient::create(transport: new GuzzleTransport($stack->client)));
            self::fail('the response must be rejected');
        } catch (MalformedResponse $malformed) {
            self::assertSame(200, $malformed->getStatusCode());
            self::assertSame($body, $malformed->getResponseBody());
        }
    }

    public function testAStateQueryKeepsANumericEtagAsTextLikeABulkRead(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"results":[{"key":"k","data":1,"etag":7}]}')]);

        $result = DaprClient::create(transport: new GuzzleTransport($stack->client))->state->query('store', []);

        self::assertSame('7', $result->results[0]->etag);
    }

    public function testAReminderRegisteredForATimestampIsReadAsTheTimeLeft(): void
    {
        $due = gmdate('Y-m-d\TH:i:s\Z', time() + 7200);
        $stack = $this->getHttpClientStack([new Response(200, body: '{"dueTime":"' . $due . '","period":""}')]);

        $reminder = $this->getNewActorHandler($stack->client)->getActorReminder(new ActorReference('id', 'Actor'), 'r');

        $seconds = new DateTimeImmutable('@0')->add($reminder->dueTime)->getTimestamp();
        self::assertEqualsWithDelta(7200, $seconds, 30);
    }

    public function testARefusedWorkflowStateKeepsABodyThatCanBeReadOnlyOnce(): void
    {
        $body = '{"instanceID":"i","runtimeStatus":"RUNNING"}';
        $once = new \GuzzleHttp\Psr7\NoSeekStream(\GuzzleHttp\Psr7\Utils::streamFor($body));
        $stack = $this->getHttpClientStack([new Response(200, body: $once)]);

        try {
            DaprClient::create(transport: new GuzzleTransport($stack->client))->workflow->getWorkflowState('i');
            self::fail('a state without its times must be refused');
        } catch (MalformedResponse $malformed) {
            self::assertSame($body, $malformed->getResponseBody());
        }
    }
}
