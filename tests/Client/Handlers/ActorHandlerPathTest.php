<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\State\Transaction;
use Dapr\Tests\DaprTests;
use DateInterval;
use GuzzleHttp\Psr7\Response;

class ActorHandlerPathTest extends DaprTests
{
    private const string BASE = '/v1.0/actors/my%20type/a%2Fb%3Fc%23d%25';

    private ActorReference $actor;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->actor = new ActorReference('a/b?c#d%', 'my type');
    }

    public function testInvokeEncodesEverySegment(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '"ok"')]);

        $this->getNewActorHandler($stack->client)->invoke('GET', $this->actor, 'do/it now');

        $this->assertRequestUri(self::BASE . '/method/do%2Fit%20now', $stack->history[0]['request']);
    }

    public function testStateEndpointsEncodeKeyAndActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '"v"'), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $transaction = new Transaction();
        $transaction->upsert('k', 'v');

        $handler->getState($this->actor, 'key/with?reserved');
        $handler->saveState($this->actor, $transaction);

        $this->assertRequestUri(self::BASE . '/state/key%2Fwith%3Freserved', $stack->history[0]['request']);
        $this->assertSame('', $stack->history[0]['request']->getUri()->getQuery());
        $this->assertRequestUri(self::BASE . '/state', $stack->history[1]['request']);
    }

    public function testReminderEndpointsEncodeName(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(200, body: 'null'), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);

        $handler->createReminder($this->actor, new Reminder('r/1 ?', new DateInterval('PT1S'), null));
        $handler->getReminder($this->actor, 'r/1 ?');
        $handler->deleteReminder($this->actor, 'r/1 ?');

        foreach ($stack->history as $call) {
            $this->assertRequestUri(self::BASE . '/reminders/r%2F1%20%3F', $call['request']);
        }
    }

    public function testTimerEndpointsEncodeName(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);

        $handler->createTimer(
            $this->actor,
            new Timer('t/1 ?', new DateInterval('PT1S'), new DateInterval('PT1S'), 'callback'),
        );
        $handler->deleteTimer($this->actor, 't/1 ?');

        foreach ($stack->history as $call) {
            $this->assertRequestUri(self::BASE . '/timers/t%2F1%20%3F', $call['request']);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['', 'TestActor', 'read'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['actor', '.', 'read'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['actor', 'TestActor', '..'])]
    public function testActorPathRejectsReservedSegmentsBeforeTransport(string $id, string $type, string $name): void
    {
        $transport = $this->createMock(\Dapr\Client\Transport\SidecarTransport::class);
        $transport->expects(self::never())->method('request');

        $this->expectException(\InvalidArgumentException::class);
        new ActorHandler($transport)->invoke('GET', new ActorReference($id, $type), $name);
    }

    public function testActorPathPreservesThreeDots(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '[]')]);
        $client = new \GuzzleHttp\Client(['handler' => $stack->handlerStack, 'base_uri' => 'http://localhost:3500']);
        $this->getNewActorHandler($client)->invoke('GET', new ActorReference('...', '...'), '...');

        $this->assertRequestUri('/v1.0/actors/.../.../method/...', $stack->history[0]['request']);
    }
}
