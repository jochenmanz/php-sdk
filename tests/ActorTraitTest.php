<?php

use Dapr\Actors\ActorReference;
use Dapr\Actors\IActor;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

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

    public function testCreateReminderDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));
        $reminder = new Reminder('my-reminder', new DateInterval('PT1S'), ['key' => 'val']);

        $this->assertTrue($actor->createReminder($reminder));

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/reminders/my-reminder', $request);
    }

    public function testDeleteReminderDelegatesToHandler(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new TraitTestActor('test-id');
        $actor->init($handler, new ActorReference('test-id', 'TraitTest'));

        $this->assertTrue($actor->deleteReminder('my-reminder'));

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

        $this->assertTrue($actor->createTimer($timer));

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

        $this->assertTrue($actor->deleteTimer('my-timer'));

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('DELETE', $request);
        $this->assertRequestUri('/v1.0/actors/TraitTest/test-id/timers/my-timer', $request);
    }
}

class TraitTestActor implements IActor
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
