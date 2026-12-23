<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\State\Transaction;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

final class ActorHandlerTest extends DaprTests
{
    public function testSaveActorStateStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $handler->saveState($reference, $transaction);
        $this->assertCount(1, $stack->history);
    }

    public function testSaveActorStateSendsAnEmptyObjectAsAnObject(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $transaction = new Transaction();
        $transaction->upsert('object', new \stdClass());
        $transaction->upsert('list', []);

        $this->getNewActorHandler($stack->client)->saveState(new ActorReference('id', 'type'), $transaction);

        $this->assertSame(
            '[{"operation":"upsert","request":{"key":"object","value":{}}},'
            . '{"operation":"upsert","request":{"key":"list","value":[]}}]',
            (string) $this->getLastRequest($stack)->getBody(),
        );
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function reminderData(): iterable
    {
        yield 'a string' => ['"hello"', 'hello'];
        yield 'a numeric string' => ['"123"', '123'];
        yield 'a number' => ['123', 123];
        yield 'an object' => ['{"a":1}', ['a' => 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reminderData')]
    public function testGetActorReminderKeepsItsDataAsSent(string $json, mixed $expected): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"dueTime":"0h0m1s0us","period":"R3/PT5S","data":' . $json . '}'),
        ]);

        $reminder = $this->getNewActorHandler($stack->client)->getReminder(new ActorReference('id', 'type'), 'r');

        $this->assertSame($expected, $reminder?->data);
        $this->assertSame(3, $reminder?->repetitions);
        $this->assertSame(5, $reminder?->period?->s);
    }

    public function testARepeatingReminderSendsItsPeriodAsAnIsoRepeatingInterval(): void
    {
        $reminder = new \Dapr\Actors\Reminder('r', new \DateInterval('PT1S'), null, new \DateInterval('PT5S'), 3);

        $this->assertSame('R3/P0Y0M0DT0H0M5S', $reminder->jsonSerialize()['period']);
    }

    public function testSaveActorStateNon204ThrowsInsteadOfReturningAFlag(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->saveState($reference, $transaction);
    }

    public function testGetActorStateWithAnUnexpectedSuccessStatusThrowsADaprExceptionWithTheStatus(): void
    {
        $stack = $this->getHttpClientStack([new Response(202)]);
        $handler = $this->getNewActorHandler($stack->client);

        try {
            $handler->getState(new ActorReference('id', 'type'), 'key');
            $this->fail('An unexpected status must not pass as a value.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            $this->assertSame(202, $failure->getStatusCode());
        }
    }

    public function testInvokingAGetOrDeleteWithAParameterIsRefusedInsteadOfDroppingIt(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '1'), new Response(200, body: '1')]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');

        foreach (['GET', 'DELETE'] as $verb) {
            try {
                $handler->invoke($verb, $reference, 'method', ['lost' => true]);
                $this->fail("{$verb} must reject a parameter");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertCount(0, $stack->history, 'No request should be sent');
        $handler->invoke('GET', $reference, 'method');
        $this->assertCount(1, $stack->history, 'GET without a parameter should still succeed');
    }

    public function testCreateActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $reminder = new \Dapr\Actors\Reminder('test', new \DateInterval('PT1S'), []);
        $handler->createReminder($reference, $reminder);
        $this->addToAssertionCount(1);
    }

    public function testCreateActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $timer = new \Dapr\Actors\Timer('test', new \DateInterval('PT1S'), new \DateInterval('PT1S'), 'method');
        $handler->createTimer($reference, $timer);
        $this->addToAssertionCount(1);
    }

    public function testDeleteActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $handler->deleteReminder($reference, 'test');
        $this->addToAssertionCount(1);
    }

    public function testDeleteActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $handler->deleteTimer($reference, 'test');
        $this->addToAssertionCount(1);
    }
}
