<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\SortOrder;
use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryFilter;
use Dapr\Client\StateQueryPagination;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQuerySort;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

final class StateQueryTest extends DaprTests
{
    public function testStateQuery(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'results' => [['key' => 'item1', 'data' => 'value1']],
                'token' => 'next-page',
            ])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $result = $handler->query('store', [
            'filter' => ['EQ' => ['key' => 'value']],
            'page' => ['limit' => 10],
        ]);

        $this->assertCount(1, $result->results);
        $this->assertSame('value1', $result->results[0]->value);
        $this->assertSame('next-page', $result->token);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/state/store/query', $request);
        $this->assertRequestBody(
            json_encode(['filter' => ['EQ' => ['key' => 'value']], 'page' => ['limit' => 10]]),
            $request,
        );
    }

    public function testStateQueryWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['results' => []])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->query('store', ['page' => ['limit' => 5]], metadata: ['zone' => 'east']);

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.zone=east', $request);
    }

    public function testStateQueryWithTypedObject(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'results' => [
                    ['key' => 'item1', 'data' => ['name' => 'test'], 'etag' => 'abc'],
                ],
                'token' => 'next-token',
            ])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $query = new StateQuery(
            filter: StateQueryFilter::equals('status', 'active'),
            sort: [new StateQuerySort(key: 'date', order: SortOrder::Descending)],
            page: new StateQueryPagination(limit: 10),
        );

        $result = $handler->query('store', $query);

        $this->assertInstanceOf(StateQueryResponse::class, $result);
        $this->assertCount(1, $result->results);
        $this->assertSame('item1', $result->results[0]->key);
        $this->assertSame(['name' => 'test'], $result->results[0]->value);
        $this->assertSame('abc', $result->results[0]->etag);
        $this->assertNull($result->results[0]->error);
        $this->assertSame('next-token', $result->token);
    }

    public function testStateQueryJsonSerialization(): void
    {
        $query = new StateQuery(
            filter: StateQueryFilter::equals('status', 'active'),
            sort: [new StateQuerySort(key: 'date', order: SortOrder::Descending)],
            page: new StateQueryPagination(limit: 10, token: 'page-2'),
        );

        $encoded = json_encode($query);
        $expected = json_encode([
            'filter' => ['EQ' => ['status' => 'active']],
            'sort' => [['key' => 'date', 'order' => 'DESC']],
            'page' => ['limit' => 10, 'token' => 'page-2'],
        ]);

        $this->assertJsonStringEqualsJsonString($expected, $encoded);
    }

    public function testStateQueryFilterSerialization(): void
    {
        $filter = StateQueryFilter::anyOf(
            StateQueryFilter::equals('person.org', 'Dev Ops'),
            StateQueryFilter::allOf(
                StateQueryFilter::equals('person.org', 'Finance'),
                StateQueryFilter::in('state', ['CA', 'WA']),
            ),
        );

        self::assertSame(
            '{"OR":[{"EQ":{"person.org":"Dev Ops"}},'
            . '{"AND":[{"EQ":{"person.org":"Finance"}},{"IN":{"state":["CA","WA"]}}]}]}',
            json_encode($filter, JSON_THROW_ON_ERROR),
        );
        self::assertSame('{}', json_encode(new StateQuery(), JSON_THROW_ON_ERROR));
    }
}
