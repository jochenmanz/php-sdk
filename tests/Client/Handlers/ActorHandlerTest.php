<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use Dapr\State\Internal\Transaction;
use Dapr\Tests\Mocks\MockTransport;
use DateInterval;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ActorHandlerTest extends TestCase
{
    public function testAReminderIsReadWithItsDataAsSent(): void
    {
        $actor = new ActorReference('id', 'type');
        foreach (['"hello"' => 'hello', '"123"' => '123', '123' => 123, '{"a":1}' => ['a' => 1]] as $json => $data) {
            $answer = '{"dueTime":"0h0m1s0us","period":"R3/PT5S","data":' . $json . '}';
            $reminder = DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->actor->getReminder($actor, 'r');

            self::assertSame([$data, 3, 5], [$reminder?->data, $reminder?->repetitions, $reminder?->period?->s]);
        }
    }

    public function testAReminderRegisteredForATimestampIsReadAsTheTimeLeft(): void
    {
        $due = gmdate('Y-m-d\TH:i:s\Z', time() + 7200);
        $transport = new MockTransport([new Response(200, [], '{"dueTime":"' . $due . '","period":""}')]);

        $reminder = DaprClient::over($transport)->actor->getReminder(new ActorReference('id', 'Actor'), 'r');

        $seconds = new DateTimeImmutable('@0')->add($reminder->dueTime)->getTimestamp();
        self::assertEqualsWithDelta(7200, $seconds, 30);
    }

    public function testAnAnswerThatConfirmsNothingIsAnError(): void
    {
        $actor = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $calls = [
            static fn(DaprClient $dapr) => $dapr->actor->saveState($actor, $transaction),
            static fn(DaprClient $dapr) => $dapr->actor->createReminder($actor, new Reminder('r', new DateInterval('PT1S'), null)),
            static fn(DaprClient $dapr) => $dapr->actor->getStates($actor, ['key']),
        ];
        foreach ($calls as $call) {
            try {
                $call(DaprClient::over(new MockTransport([new Response(202, [], '"x"')])));
                self::fail('HTTP 202 must not pass');
            } catch (DaprException $failure) {
                self::assertSame(202, $failure->getStatusCode());
            }
        }
    }
}
