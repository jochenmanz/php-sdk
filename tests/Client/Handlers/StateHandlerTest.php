<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\BulkStateItem;
use Dapr\Client\DaprClient;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQueryResult;
use Dapr\Client\StateTransactionRequest;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\State\StateItem;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class StateHandlerTest extends TestCase
{
    public function testGetReturnsWhatASaveNeedsToSendItBack(): void
    {
        $state = DaprClient::over(new MockTransport([new Response(200, ['Etag' => 'abc'], '"data"'), new Response(204)]))->state;

        self::assertEquals(new StateItem('key', 'data', null, 'abc', ['zone' => 'w']), $state->get('store', 'key', metadata: ['zone' => 'w']));
        $missing = $state->get('store', 'missing');
        self::assertSame(['missing', null, null], [$missing->key, $missing->value, $missing->etag]);
    }

    public function testABulkReadTellsAMissingKeyFromANullAndFromAnError(): void
    {
        $answer = '[{"key":"123","data":null,"etag":"e"},{"key":"name"},{"key":"bad","error":"timeout"}]';
        $items = DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->state->getBulk('store', ['123', 'name', 'bad']);

        self::assertEquals([
            '123' => new BulkStateItem('123', null, 'e', true),
            'name' => new BulkStateItem('name'),
            'bad' => new BulkStateItem('bad', error: 'timeout'),
        ], $items);
    }

    public function testAQueryReturnsItsResultsAndTheTokenOfTheNextPage(): void
    {
        $answer = '{"results":[{"key":"a","data":{"n":1},"etag":7},{"key":"b","error":"boom"},{"key":"c","data":1,"etag":"x"}],"token":"next"}';

        self::assertEquals(
            new StateQueryResponse([new StateQueryResult('a', ['n' => 1], '7', null), new StateQueryResult('b', null, null, 'boom'), new StateQueryResult('c', 1, 'x', null)], 'next'),
            DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->state->query('store', []),
        );
    }

    public function testOnlyAWriteThatCameTooLateIsAConflict(): void
    {
        $item = new StateItem('k', 'v', etag: 'old');
        $writes = [
            'save' => static fn(DaprClient $dapr) => $dapr->state->save('store', $item),
            'delete' => static fn(DaprClient $dapr) => $dapr->state->delete('store', $item),
            'transaction' => static fn(DaprClient $dapr) => $dapr->state->transaction('store', [StateTransactionRequest::delete('k', etag: 'old')]),
        ];
        foreach ($writes as $name => $write) {
            foreach ([409 => EtagConflict::class, 500 => DaprException::class, 302 => DaprException::class] as $status => $class) {
                try {
                    $write(DaprClient::over(new MockTransport([new Response($status, [], '{"errorCode":"ERR","message":"m"}')])));
                    self::fail("{$name}: HTTP {$status} must not pass as written");
                } catch (DaprException $failure) {
                    self::assertSame([$class, $status, 'ERR: m'], [$failure::class, $failure->getStatusCode(), $failure->getMessage()]);
                }
            }
        }
    }
}
