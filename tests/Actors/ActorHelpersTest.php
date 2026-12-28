<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use DateInterval;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

interface TraitTestCalendar
{
    public function listReminders(): array;

    public function getTimer(): int;
}

class ActorHelpersTest extends TestCase
{
    public function testAnActorCreatesAndDeletesItsOwnTimersAndReminders(): void
    {
        $transport = new MockTransport(array_fill(0, 4, new Response(204)));
        $actor = new HelpersTestActor('i');
        $actor->init(DaprClient::over($transport)->actor, new ActorReference('i', 'T'));

        $actor->createReminder(new Reminder('r', new DateInterval('PT1S'), ['key' => 'val']));
        $actor->deleteReminder('r');
        $actor->createTimer(new Timer('t', new DateInterval('PT1S'), new DateInterval('PT2S'), 'callback'));
        $actor->deleteTimer('t');

        self::assertSame(
            [
                'POST /v1.0/actors/T/i/reminders/r',
                'DELETE /v1.0/actors/T/i/reminders/r',
                'POST /v1.0/actors/T/i/timers/t',
                'DELETE /v1.0/actors/T/i/timers/t',
            ],
            array_map(
                static fn(array $call): string => "{$call['request']->getMethod()} {$call['request']->getUri()->getPath()}",
                $transport->history,
            ),
        );
    }

    public function testTimersAndRemindersAreRead(): void
    {
        $timer = '{"name":"7","actorType":"T","actorID":"i","dueTime":"0h0m1s","period":"@every 1m0s","callback":"tick","data":"123"}';
        $transport = new MockTransport([
            new Response(200, body: '{"timers":[' . $timer . ',{"name":"once","ttl":"2026-12-23T18:13:13Z"}]}'),
            new Response(200, body: $timer),
            new Response(200, body: '{"reminders":[{"name":"r","dueTime":"0h5m0s","period":"@every 5m0s","data":"x"}]}'),
            new Response(200, body: '{"reminders":[]}'),
        ]);
        $actor = new HelpersTestActor('i');
        $actor->init(DaprClient::over($transport)->actor, new ActorReference('i', 'T'));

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
            array_map(static fn(array $call): string => $call['request']->getUri()->getPath(), $transport->history),
        );
    }

    public function testAProxyCallsAnActorsOwnMethodsWithTheSameNames(): void
    {
        $transport = new MockTransport([new Response(200, body: '["dentist"]'), new Response(200, body: '7')]);
        $calendar = new \Dapr\Actors\ActorProxy(DaprClient::over($transport)->actor)->get(TraitTestCalendar::class, 'i', 'T');

        self::assertSame(['dentist'], $calendar->listReminders());
        self::assertSame(7, $calendar->getTimer());
        self::assertSame(
            ['/v1.0/actors/T/i/method/listReminders', '/v1.0/actors/T/i/method/getTimer'],
            array_map(static fn(array $call): string => $call['request']->getUri()->getPath(), $transport->history),
        );
    }

    public function testRemindersOfAnActorWithASimilarIdAreLeftOut(): void
    {
        $transport = new MockTransport([
            new Response(200, body: '{"reminders":[{"name":"own","actorID":"i"},{"name":"other","actorID":"i||b"},{"name":"old"}]}'),
        ]);
        $reminders = DaprClient::over($transport)->actor->listReminders(new ActorReference('i', 'T'));

        self::assertSame(['own', 'old'], array_column($reminders, 'name'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['-5s'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2020-01-01T00:00:00Z'])]
    public function testADueTimeInThePastIsZero(string $dueTime): void
    {
        $transport = new MockTransport([new Response(200, body: '{"dueTime":"' . $dueTime . '"}')]);
        $timer = DaprClient::over($transport)->actor->getTimer(new ActorReference('i', 'T'), 't');

        self::assertEquals(new DateInterval('PT0S'), $timer?->dueTime);
    }

    public function testOnlyAMissingTimerOrReminderIsNull(): void
    {
        $error = static fn(int $status, string $code): Response => new Response($status, body: json_encode(['errorCode' => $code]));
        $transport = new MockTransport([
            $error(404, 'ERR_ACTOR_TIMER_NOT_FOUND'),
            $error(404, 'ERR_ACTOR_REMINDER_NOT_FOUND'),
            $error(403, 'ERR_ACTOR_TIMER_NOT_OWNED'),
        ]);
        $handler = DaprClient::over($transport)->actor;
        $reference = new ActorReference('i', 'T');
        self::assertNull($handler->getTimer($reference, 'x'));
        self::assertNull($handler->getReminder($reference, 'x'));

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->getTimer($reference, 'x');
    }

    public function testAnActorHasTheTypeItIsRegisteredUnder(): void
    {
        $actor = new HelpersTestActor('7');
        $actor->init(DaprClient::over(new MockTransport())->actor, new ActorReference('7', 'ShoppingCart'));

        $this->assertSame('ShoppingCart', $actor->getType());
    }
}

class HelpersTestActor extends Actor {}
