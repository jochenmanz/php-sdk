<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\StateTransactionRequest;
use Dapr\Testing\FakeSidecar;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dapr mishandles a transaction unless every outbox event comes directly before the upsert of its key.
 */
class OutboxEventsTest extends TestCase
{
    /**
     * @param list<StateTransactionRequest> $operations
     */
    #[DataProvider('orders')]
    public function testEveryEventIsSentDirectlyBeforeItsUpsert(array $operations): void
    {
        $sidecar = new FakeSidecar();
        $sidecar->client()->state->transaction('store', $operations);

        self::assertSame(
            ['upsert x', 'event a', 'upsert a', 'delete a', 'event 7', 'upsert 7'],
            array_map(
                static fn(array $sent): string => (
                    (isset($sent['request']['metadata']) ? 'event' : $sent['operation']) . " {$sent['request']['key']}"
                ),
                $sidecar->requests[0]->json()['operations'],
            ),
        );
    }

    /**
     * @return iterable<string, array{list<StateTransactionRequest>}>
     */
    public static function orders(): iterable
    {
        $upsert = static fn(string $key) => StateTransactionRequest::upsert($key, 1);
        $event = static fn(string $key) => StateTransactionRequest::outboxEvent($key, 2);
        $delete = StateTransactionRequest::delete('a');

        yield 'after each upsert' => [[$upsert('x'), $upsert('a'), $event('a'), $delete, $upsert('7'), $event('7')]];
        yield 'all at the end' => [[$upsert('x'), $upsert('a'), $delete, $upsert('7'), $event('a'), $event('7')]];
        yield 'all at the start' => [[$event('7'), $event('a'), $upsert('x'), $upsert('a'), $delete, $upsert('7')]];
    }

    public function testAnEventThatDaprWouldLoseIsRejected(): void
    {
        $state = new FakeSidecar()->client()->state;
        $event = StateTransactionRequest::outboxEvent('a', 1);
        foreach ([
            [$event],
            [StateTransactionRequest::upsert('a', 1, metadata: ['outbox.projection' => ' True '])],
            [StateTransactionRequest::delete('a'), $event],
            [StateTransactionRequest::upsert('a', 1), $event, $event],
        ] as $operations) {
            try {
                $state->transaction('store', $operations);
                self::fail('Expected a rejection');
            } catch (InvalidArgumentException $refusal) {
                self::assertStringContainsString("'a'", $refusal->getMessage());
            }
        }
    }
}
