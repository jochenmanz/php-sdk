<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\StateTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\State\StateItem;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

final class StateHandlerTest extends DaprTests
{
    public function testDeleteState()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(204)
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $handler->delete('store', 'key1');
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store/key1', $request);
        $this->assertRequestMethod('DELETE', $request);
    }

    public function testSaveBulkStateSucceedsOn200(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');
        $handler->save('store', $item);
        $this->assertCount(1, $stack->history);
    }

    public function testGetReturnsWhatASaveNeedsToSendItBack(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, headers: ['Etag' => ['abc']], body: '"data"'),
            new Response(204),
        ]);

        $item = $this->getNewStateHandler($stack->client)->get('store', 'a-key', metadata: ['test' => 'meta']);

        $this->assertEquals(new StateItem('a-key', 'data', null, 'abc', ['test' => 'meta']), $item);
        $this->assertRequestMethod('GET', $stack->history[0]['request']);
        $this->assertRequestUri('/v1.0/state/store/a-key', $stack->history[0]['request']);
        $this->assertRequestQueryString('metadata.test=meta', $stack->history[0]['request']);
    }

    public function testSaveSendsTheStateItem(): void
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(200)
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $handler->save(
            'store',
            new StateItem('a-key', 'a-value', Consistency::StrongLastWrite, '123', ['ok' => 'test'])
        );
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    [
                        'key' => 'a-key',
                        'value' => 'a-value',
                        'etag' => '123',
                        'options' => [
                            'consistency' => 'strong',
                            'concurrency' => 'first-write',
                        ],
                        'metadata' => [
                            'ok' => 'test',
                        ],
                    ],
                ]
            ),
            $request
        );
    }

    public function testSaveSendsEveryItemInOneRequest(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->save('store', new StateItem('a', 1), new StateItem('b', 2));

        $this->assertCount(1, $stack->history);
        $this->assertRequestBody('[{"key":"a","value":1},{"key":"b","value":2}]', $stack->history[0]['request']);
    }

    public function testSaveWithNamedOrAssociativeItemsStillSendsAJsonArray(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->save('store', first: new StateItem('a', 1), second: new StateItem('b', 2));

        $this->assertRequestBody('[{"key":"a","value":1},{"key":"b","value":2}]', $stack->history[0]['request']);
    }

    public function testGetStateReturnsNullForMissingKey(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $item = $handler->get('store', 'missing');

        $this->assertInstanceOf(StateItem::class, $item);
        $this->assertSame('missing', $item->key);
        $this->assertNull($item->value);
        $this->assertNull($item->etag);
    }

    public function testDeleteStateThrowsOnError(): void
    {
        $stack = $this->getHttpClientStack([new Response(500, body: '{"errorCode":"ERR_STATE_DELETE"}')]);
        $handler = $this->getNewStateHandler($stack->client);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->delete('store', 'key');
    }

    public function testTryDeleteStateSendsEtagAndMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->delete('store', new StateItem('key', null, etag: '7', metadata: ['partitionKey' => 'p']));

        $request = $stack->history[0]['request'];
        $this->assertRequestHasHeaders(['If-Match' => '7'], $request);
        $this->assertRequestQueryString('consistency=eventual&concurrency=first-write&metadata.partitionKey=p', $request);
    }

    public function testTransactionReindexesOperationsAndOmitsEmptyMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->transaction('store', ['operation-name' => StateTransactionRequest::upsert('k', 42)]);

        $this->assertRequestBody(
            json_encode(['operations' => [['operation' => 'upsert', 'request' => ['key' => 'k', 'value' => 42]]]]),
            $stack->history[0]['request'],
        );
    }

    public function testStateWriteRequiresASuccessStatus(): void
    {
        $stack = $this->getHttpClientStack([new Response(302)]);
        $handler = $this->getNewStateHandler($stack->client);

        try {
            $handler->save('store', new StateItem('key', 'value'));
            self::fail('The sidecar did not confirm the state write.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            self::assertSame(302, $failure->getStatusCode());
        }
    }

    public function testSaveSendsExplicitOptionsWithoutAnEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);
        $handler->save('store', new StateItem('key', 'value', Consistency::StrongFirstWrite));

        $this->assertRequestBody(
            '[{"key":"key","value":"value","options":{"consistency":"strong","concurrency":"first-write"}}]',
            $stack->history[0]['request'],
        );
    }

    public function testSaveBulkStateSucceedsOn204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');
        $handler->save('store', $item);
        $this->assertCount(1, $stack->history);
    }

    public function testSaveBulkStateThrowsOnError(): void
    {
        $stack = $this->getHttpClientStack([new Response(500)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->save('store', $item);
    }

    public function testWritesThrowEtagConflictOnlyOnAConflictStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(409, body: '{"errorCode":"ERR_STATE_SAVE","message":"possible etag mismatch"}'),
            new Response(409),
            new Response(500, body: '{"errorCode":"ERR_STATE_SAVE","message":"store down"}'),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $writes = [
            static fn() => $handler->save('store', new StateItem('k', 'v', etag: 'old')),
            static fn() => $handler->delete('store', new StateItem('k', null, etag: 'old')),
        ];
        foreach ($writes as $write) {
            try {
                $write();
                self::fail('A conflicting write was accepted.');
            } catch (\Dapr\Exceptions\EtagConflict $conflict) {
                self::assertSame(409, $conflict->getStatusCode());
            }
        }
        try {
            $writes[0]();
            self::fail('A failing write was accepted.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            self::assertNotInstanceOf(\Dapr\Exceptions\EtagConflict::class, $failure);
            self::assertSame('ERR_STATE_SAVE: store down', $failure->getMessage());
        }
    }

    public function testBulkKeysRetainLookupIdentity(): void
    {
        $stack = $this->getHttpClientStack([new Response(
            200,
            body: '[{"key":"123","data":null,"etag":"e"},{"key":"name"},{"key":"bad","error":"timeout"}]',
        )]);
        $result = new StateHandler($stack->client)->getBulk('store', ['123', 'name', 'bad']);
        self::assertEquals(new \Dapr\Client\BulkStateItem('123', null, 'e', true), $result['123']);
        self::assertEquals(new \Dapr\Client\BulkStateItem('name'), $result['name']);
        self::assertSame('timeout', $result['bad']->error);
        self::assertFalse($result['bad']->found);
    }

    public function testDeleteStateDeletesEveryKeyWithItsEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);

        new StateHandler($stack->client)->delete(
            'store',
            '0',
            new StateItem('1', null, Consistency::StrongFirstWrite, 'e1', ['partition' => 'item']),
        );

        self::assertCount(2, $stack->history);
        $this->assertRequestMethod('DELETE', $stack->history[0]['request']);
        $plain = $stack->history[0]['request'];
        $conditional = $stack->history[1]['request'];
        $this->assertRequestUri('/v1.0/state/store/0', $plain);
        $this->assertRequestUri('/v1.0/state/store/1', $conditional);
        self::assertFalse($plain->hasHeader('If-Match'));
        self::assertSame('e1', $conditional->getHeaderLine('If-Match'));
        parse_str($plain->getUri()->getQuery(), $plainQuery);
        parse_str($conditional->getUri()->getQuery(), $conditionalQuery);
        self::assertSame('eventual', $plainQuery['consistency']);
        self::assertSame('last-write', $plainQuery['concurrency']);
        self::assertSame('item', $conditionalQuery['metadata_partition']);
        self::assertSame('strong', $conditionalQuery['consistency']);
        self::assertSame('first-write', $conditionalQuery['concurrency']);
    }

    /** @return iterable<string, array{Closure(\Dapr\Client\Handlers\StateHandler): mixed}> */
    public static function bodyKeyCalls(): iterable
    {
        yield 'save' => [static fn($handler): mixed => $handler->save('store', new StateItem('', 1))];
        yield 'bulk get' => [static fn($handler): mixed => $handler->getBulk('store', ['a', '..'])];
        yield 'transaction' => [static fn($handler): mixed => $handler->transaction('store', [
            StateTransactionRequest::delete('.'),
        ])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bodyKeyCalls')]
    public function testAnInvalidKeyInARequestBodyIsRejectedBeforeAnyRequest(Closure $call): void
    {
        $stack = $this->getHttpClientStack([]);

        try {
            $call($this->getNewStateHandler($stack->client));
            self::fail('An empty, "." or ".." key must be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertCount(0, $stack->history);
    }

    public function testTransactionDeleteWithEtagSendsFirstWriteEvenWhenLastWriteIsRequested(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->transaction('store', [
            'op' => StateTransactionRequest::delete('k', Consistency::EventualLastWrite, 'etag-1'),
        ]);

        $body = json_decode((string) $stack->history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('first-write', $body['operations'][0]['request']['options']['concurrency'] ?? null);
    }

    public function testDeleteWithEtagSendsFirstWriteEvenWhenLastWriteIsRequested(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->delete('store', new StateItem('k', null, Consistency::EventualLastWrite, 'etag-1'));

        $request = $stack->history[0]['request'];
        $this->assertRequestHasHeaders(['If-Match' => 'etag-1'], $request);
        self::assertStringContainsString('concurrency=first-write', $request->getUri()->getQuery());
    }
}
