<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\State\Internal\Transaction;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Actor type, id and names are user data. A reserved character in one must stay inside its own path segment.
 */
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

        $this->getNewActorHandler($stack->client)->invokeActorMethod('GET', $this->actor, 'do/it now');

        $this->assertRequestUri(self::BASE . '/method/do%2Fit%20now', $stack->history[0]['request']);
    }

    public function testStateEndpointsEncodeKeyAndActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '"v"'), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $transaction = new Transaction();
        $transaction->upsert('k', 'v');

        $handler->getActorState($this->actor, 'key/with?reserved');
        $handler->saveActorState($this->actor, $transaction);

        $this->assertRequestUri(self::BASE . '/state/key%2Fwith%3Freserved', $stack->history[0]['request']);
        $this->assertSame('', $stack->history[0]['request']->getUri()->getQuery());
        $this->assertRequestUri(self::BASE . '/state', $stack->history[1]['request']);
    }

    public function testReminderEndpointsEncodeName(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(200, body: 'null'), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);

        $handler->createActorReminder($this->actor, new Reminder('r/1 ?', new DateInterval('PT1S'), null));
        $handler->getActorReminder($this->actor, 'r/1 ?');
        $handler->deleteActorReminder($this->actor, 'r/1 ?');

        foreach ($stack->history as $call) {
            $this->assertRequestUri(self::BASE . '/reminders/r%2F1%20%3F', $call['request']);
        }
    }

    public function testTimerEndpointsEncodeName(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);

        $handler->createActorTimer(
            $this->actor,
            new Timer('t/1 ?', new DateInterval('PT1S'), new DateInterval('PT1S'), 'callback'),
        );
        $handler->deleteActorTimer($this->actor, 't/1 ?');

        foreach ($stack->history as $call) {
            $this->assertRequestUri(self::BASE . '/timers/t%2F1%20%3F', $call['request']);
        }
    }
}
