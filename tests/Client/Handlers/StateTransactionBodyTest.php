<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\StateTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class StateTransactionBodyTest extends TestCase
{
    /**
     * @param list<StateTransactionRequest> $operations
     * @param list<array<string, mixed>> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('operations')]
    public function testOperationsAreSentWithOnlyTheFieldsTheyCarry(array $operations, array $expected): void
    {
        $transport = new MockTransport([new Response(204)]);

        DaprClient::over($transport)->state->transaction('store', $operations);

        self::assertSame(json_encode(['operations' => $expected]), (string) $transport->history[0]['request']->getBody());
    }

    /** @return iterable<string, array{list<StateTransactionRequest>, list<array<string, mixed>>}> */
    public static function operations(): iterable
    {
        $strong = Consistency::StrongFirstWrite;
        $options = ['consistency' => 'strong', 'concurrency' => 'first-write'];

        yield 'an event for the outbox' => [
            [StateTransactionRequest::upsert('k', 'secret'), StateTransactionRequest::outboxEvent('k', ['id' => 1])],
            [
                ['operation' => 'upsert', 'request' => [
                    'key' => 'k',
                    'value' => ['id' => 1],
                    'metadata' => ['outbox.projection' => 'true', 'contentType' => 'application/json'],
                ]],
                ['operation' => 'upsert', 'request' => ['key' => 'k', 'value' => 'secret']],
            ],
        ];
        yield 'delete by key' => [
            [StateTransactionRequest::delete('k')],
            [['operation' => 'delete', 'request' => ['key' => 'k']]],
        ];
        yield 'delete with etag and no consistency' => [
            [StateTransactionRequest::delete('k', etag: '3')],
            [
                [
                    'operation' => 'delete',
                    'request' => [
                        'key' => 'k',
                        'etag' => '3',
                        'options' => ['consistency' => 'eventual', 'concurrency' => 'first-write'],
                    ],
                ],
            ],
        ];
        yield 'delete with consistency but no etag' => [
            [StateTransactionRequest::delete('k', consistency: $strong)],
            [[
                'operation' => 'delete',
                'request' => [
                    'key' => 'k',
                    // first-write requires an ETag; without one, only the consistency level is sent.
                    'options' => ['consistency' => 'strong', 'concurrency' => 'last-write'],
                ],
            ]],
        ];
        yield 'delete with everything' => [
            [StateTransactionRequest::delete('k', $strong, '3', ['partitionKey' => 'p'])],
            [
                [
                    'operation' => 'delete',
                    'request' => [
                        'key' => 'k',
                        'etag' => '3',
                        'metadata' => ['partitionKey' => 'p'],
                        'options' => $options,
                    ],
                ],
            ],
        ];
        yield 'upsert of a null value' => [
            [StateTransactionRequest::upsert('k', null)],
            [['operation' => 'upsert', 'request' => ['key' => 'k', 'value' => null]]],
        ];
        yield 'upsert with first-write but no etag' => [
            [StateTransactionRequest::upsert('k', 'v', consistency: $strong)],
            [[
                'operation' => 'upsert',
                'request' => [
                    'key' => 'k',
                    'value' => 'v',
                    'options' => ['consistency' => 'strong', 'concurrency' => 'last-write'],
                ],
            ]],
        ];
        yield 'upsert with everything' => [
            [StateTransactionRequest::upsert('k', ['a' => 1], Consistency::StrongLastWrite, '9', ['m' => true, 'ttlInSeconds' => 60])],
            [
                [
                    'operation' => 'upsert',
                    'request' => [
                        'key' => 'k',
                        'value' => ['a' => 1],
                        'etag' => '9',
                        'metadata' => ['m' => 'true', 'ttlInSeconds' => '60'],
                        'options' => $options,
                    ],
                ],
            ],
        ];
        yield 'upsert with etag and no consistency' => [
            [StateTransactionRequest::upsert('k', 'v', etag: '0')],
            [[
                'operation' => 'upsert',
                'request' => [
                    'key' => 'k',
                    'value' => 'v',
                    'etag' => '0',
                    'options' => ['consistency' => 'eventual', 'concurrency' => 'first-write'],
                ],
            ]],
        ];
    }
}
