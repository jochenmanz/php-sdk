<?php

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Actor;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\DaprTests;
use DateInterval;
use GuzzleHttp\Psr7\Response;

interface TraitTestCalendar
{
    public function listReminders(): array;

    public function getTimer(): int;
}

class ActorTraitTest extends DaprTests
{
    private function createActor(): TraitTestActor
    {
        $actor = new TraitTestActor('test-id');
        $reference = new ActorReference('test-id', 'TraitTest');
        $actor->init($this->createStub(ActorHandler::class), $reference);
        return $actor;
    }

    public function testInitStoresReference(): void
    {
        $actor = $this->createActor();
        $this->assertNotNull($actor->getReference());
        $this->assertSame('test-id', $actor->getReference()->getActorId());
        $this->assertSame('TraitTest', $actor->getReference()->getActorType());
    }

    public function testAnActorHasTheTypeItIsRegisteredUnder(): void
    {
        $actor = new class('7') extends \Dapr\Actors\AbstractActor {};
        $actor->init($this->createStub(ActorHandler::class), new ActorReference('7', 'ShoppingCart'));

        $this->assertSame('ShoppingCart', $actor->getType());
        $this->assertEquals(new ActorReference('7', 'ShoppingCart'), ActorReference::get($actor));
    }

    public function testCreateReminderDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));
        $reminder = new Reminder('my-reminder', new DateInterval('PT1S'), ['key' => 'val']);

        $actor->createReminder($reminder);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/reminders/my-reminder', $request);
    }

    public function testTimersAndRemindersAreRead(): void
    {
        $timer = '{"name":"7","actorType":"T","actorID":"i","dueTime":"0h0m1s","period":"@every 1m0s","callback":"tick","data":"123"}';
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"timers":[' . $timer . ',{"name":"once","ttl":"2026-12-23T18:13:13Z"}]}'),
            new Response(200, body: $timer),
            new Response(200, body: '{"reminders":[{"name":"r","dueTime":"0h5m0s","period":"@every 5m0s","data":"x"}]}'),
            new Response(200, body: '{"reminders":[]}'),
        ]);
        $actor = new TraitTestActor('i');
        $actor->init($this->getNewActorHandler($stack->client), new ActorReference('i', 'T'));

        $tick = new Timer('7', new DateInterval('PT1S'), new DateInterval('PT1M'), 'tick', '123');
        self::assertEquals([$tick, new Timer('once', new DateInterval('PT0S'), new DateInterval('PT0S'), '')], $actor->listTimers());
        self::assertEquals($tick, $actor->getTimer('7'));
        self::assertEquals(
            [new Reminder('r', new DateInterval('PT5M'), 'x', new DateInterval('PT5M'))],
            $actor->listReminders(),
        );
        self::assertSame([], $actor->listReminders());
        self::assertSame(
            ['/v1.0/actors/T/i/timers', '/v1.0/actors/T/i/timers/7', '/v1.0/actors/T/i/reminders', '/v1.0/actors/T/i/reminders'],
            array_map(static fn(array $call): string => $call['request']->getUri()->getPath(), $stack->history),
        );
    }

    public function testAProxyCallsAnActorsOwnMethodsWithTheSameNames(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["dentist"]'), new Response(200, body: '7')]);
        $calendar = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(TraitTestCalendar::class, 'i', 'T');

        self::assertSame(['dentist'], $calendar->listReminders());
        self::assertSame(7, $calendar->getTimer());
        self::assertSame(
            ['/v1.0/actors/T/i/method/listReminders', '/v1.0/actors/T/i/method/getTimer'],
            array_map(static fn(array $call): string => $call['request']->getUri()->getPath(), $stack->history),
        );
    }

    public function testRemindersOfAnActorWithASimilarIdAreLeftOut(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"reminders":[{"name":"own","actorID":"i"},{"name":"other","actorID":"i||b"},{"name":"old"}]}'),
        ]);
        $reminders = $this->getNewActorHandler($stack->client)->listReminders(new ActorReference('i', 'T'));

        self::assertSame(['own', 'old'], array_column($reminders, 'name'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['-5s'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2020-01-01T00:00:00Z'])]
    public function testADueTimeInThePastIsZero(string $dueTime): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"dueTime":"' . $dueTime . '"}')]);
        $timer = $this->getNewActorHandler($stack->client)->getTimer(new ActorReference('i', 'T'), 't');

        self::assertEquals(new DateInterval('PT0S'), $timer?->dueTime);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['ERR_ACTOR_TIMER_NON_HOSTED'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ERR_ACTOR_TIMER_NOT_OWNED'])]
    public function testOnlyAMissingTimerOrReminderIsNull(string $code): void
    {
        $error = static fn(int $status, string $code): Response => new Response($status, body: json_encode(['errorCode' => $code]));
        $stack = $this->getHttpClientStack([
            $error(404, 'ERR_ACTOR_TIMER_NOT_FOUND'),
            $error(404, 'ERR_ACTOR_REMINDER_NOT_FOUND'),
            $error(403, $code),
        ]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('i', 'T');
        self::assertNull($handler->getTimer($reference, 'x'));
        self::assertNull($handler->getReminder($reference, 'x'));

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->getTimer($reference, 'x');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['"timers"'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"timers":{"a":1}}'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"timers":[{"dueTime":"1s"}]}'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"timers":[{"name":"a","dueTime":"soon"}]}'])]
    public function testAnUnreadableListIsMalformed(string $body): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: $body)]);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $this->getNewActorHandler($stack->client)->listTimers(new ActorReference('i', 'T'));
    }

    public function testDeleteReminderDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));

        $actor->deleteReminder('my-reminder');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('DELETE', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/reminders/my-reminder', $request);
    }

    public function testCreateTimerDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));
        $timer = new Timer('my-timer', new DateInterval('PT1S'), new DateInterval('PT2S'), 'callback');

        $actor->createTimer($timer);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/timers/my-timer', $request);
    }

    public function testDeleteTimerDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));

        $actor->deleteTimer('my-timer');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('DELETE', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/timers/my-timer', $request);
    }
}

class TraitTestActor implements Actor
{
    use \Dapr\Actors\ActorTrait;

    public function __construct(private string $id) {}

    public function getType(): string
    {
        return 'TraitTest';
    }

    public function getId(): mixed
    {
        return $this->id;
    }

    public function remind(string $name, Reminder $data): void {}
    public function onActivation(): void {}
    public function onDeactivation(): void {}

    public function getReference(): ActorReference
    {
        return $this->getActorReference();
    }
}
