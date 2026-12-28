<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\StateTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class StateTransactionBodyTest extends DaprTests
{
    /**
     * @param list<StateTransactionRequest> $operations
     * @param list<array<string, mixed>> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('operations')]
    public function testOperationsAreSentWithOnlyTheFieldsTheyCarry(array $operations, array $expected): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);

        $this->getNewStateHandler($stack->client)->transaction('store', $operations);

        $this->assertRequestBody(json_encode(['operations' => $expected]), $stack->history[0]['request']);
    }

    /** @return iterable<string, array{list<StateTransactionRequest>, list<array<string, mixed>>}> */
    public static function operations(): iterable
    {
        $strong = Consistency::StrongFirstWrite;
        $eventual = Consistency::EventualLastWrite;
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
        yield 'upsert with metadata only' => [
            [StateTransactionRequest::upsert('k', 'v', metadata: ['ttlInSeconds' => '5'])],
            [
                [
                    'operation' => 'upsert',
                    'request' => ['key' => 'k', 'value' => 'v', 'metadata' => ['ttlInSeconds' => '5']],
                ],
            ],
        ];
        yield 'upsert with consistency but no etag' => [
            [StateTransactionRequest::upsert('k', 'v', consistency: $eventual)],
            [[
                'operation' => 'upsert',
                'request' => [
                    'key' => 'k',
                    'value' => 'v',
                    'options' => ['consistency' => 'eventual', 'concurrency' => 'last-write'],
                ],
            ]],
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
        yield 'mixed operations keep their order' => [
            [StateTransactionRequest::delete('a'), StateTransactionRequest::upsert('b', 1)],
            [
                ['operation' => 'delete', 'request' => ['key' => 'a']],
                ['operation' => 'upsert', 'request' => ['key' => 'b', 'value' => 1]],
            ],
        ];
    }

    public function testBodyMetadataIsAStringMap(): void
    {
        self::assertSame(
            '{"key":"k","value":1,"metadata":{"ttlInSeconds":"60","contentType":"text\/plain","partial":"true"}}',
            json_encode(new \Dapr\State\StateItem('k', 1, metadata: [
                'ttlInSeconds' => 60,
                'contentType' => 'text/plain',
                'partial' => true,
            ])),
        );
    }
}
