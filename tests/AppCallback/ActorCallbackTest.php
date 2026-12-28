<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\Reminder;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

#[\Dapr\Actors\Attributes\ActorInterface]
interface DecoratedCallbackApi
{
    public function decorationLabel(): string;
}

final class DecoratedCallbackActor extends CallbackActor implements DecoratedCallbackApi
{
    #[\Override]
    public function whoAmI(): string
    {
        return 'decorated ' . parent::whoAmI();
    }

    public function decorationLabel(): string
    {
        return 'local decoration';
    }
}

final class ActorCallbackTest extends AppHandlerTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function methodCalls(): iterable
    {
        yield 'an array, method in another case' => ['a1/method/ECHO', '{"k":[1,2]}', '{"k":[1,2]}'];
        yield 'false' => ['a1/method/reflect', 'false', '{"type":"bool","value":false}'];
        yield 'empty text' => ['a1/method/reflect', '""', '{"type":"string","value":""}'];
        yield 'no body, encoded actor ID' => ['a%2Fb%2541/method/whoAmI', '', '"a\/b%41"'];
        yield 'null is no argument' => ['a1/method/whoAmI', 'null', '"a1"'];
    }

    #[DataProvider('methodCalls')]
    public function testAMethodReceivesItsArgumentAndAnswersJson(string $target, string $body, string $answer): void
    {
        $response = $this->handler()->handle($this->request('PUT', "/actors/CallbackActor/{$target}", $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame($answer, (string) $response->getBody());
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function scheduledData(): iterable
    {
        yield 'object' => ['"data":{"n":2},', ['n' => 2]];
        yield 'text' => ['"data":"hello",', 'hello'];
        yield 'digits as text' => ['"data":"123",', '123'];
        yield 'number' => ['"data":0,', 0];
        yield 'false' => ['"data":false,', false];
        yield 'empty text' => ['"data":"",', ''];
    }

    #[DataProvider('scheduledData')]
    public function testTimersAndRemindersReceiveTheirDataAsSent(string $json, mixed $data): void
    {
        $handler = $this->handler();
        $schedule = $json . '"dueTime":"0h0m1s0ms","period":"0h0m5s0ms"}';

        $timer = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/timer/x', '{"callback":"TICK",' . $schedule));
        $reminder = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/remind/wake', '{' . $schedule));

        self::assertSame([200, 200], [$timer->getStatusCode(), $reminder->getStatusCode()]);
        self::assertSame('', (string) $reminder->getBody());
        self::assertSame([['tick', $data], ['remind:wake', $data]], CallbackActor::$log);
    }

    public function testAReminderRegisteredForATimestampIsDueNow(): void
    {
        $due = null;
        CallbackActor::$onRemind = static function (Reminder $reminder) use (&$due): void {
            $due = $reminder->dueTime;
        };
        $body = '{"data":null,"dueTime":"2020-01-01T10:00:00.5+01:00","period":""}';

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('0 00:00:00', $due?->format('%d %H:%I:%S'));
    }

    public function testAReminderBringsItsNameAndSchedule(): void
    {
        $received = [];
        CallbackActor::$onRemind = static function (Reminder $reminder) use (&$received): void {
            $received[] = [$reminder->name, $reminder->period?->s, $reminder->repetitions];
        };
        foreach (['{"period":"0h0m5s0ms","repetitions":3}', '{"dueTime":null,"period":null,"repetitions":null}'] as $body) {
            $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));
            self::assertSame(200, $response->getStatusCode());
        }

        self::assertSame([['wake', 5, 3], ['wake', null, -1]], $received);
    }

    /** @return iterable<string, array{string, string}> */
    public static function outsideTheRemoteInterface(): iterable
    {
        yield 'unknown actor type' => ['Nope/a1/method/echo', '[]'];
        yield 'unknown method' => ['CallbackActor/a1/method/doesNotExist', ''];
        yield 'public method that no remote interface declares' => ['CallbackActor/a1/method/localLabel', ''];
        yield 'the same through a timer' => ['CallbackActor/a1/method/timer/x', '{"callback":"localLabel"}'];
        yield 'protected method' => ['CallbackActor/a1/method/hidden', ''];
        yield 'constructor' => ['CallbackActor/a1/method/__construct', ''];
    }

    #[DataProvider('outsideTheRemoteInterface')]
    public function testOnlyTheRemoteInterfaceOfARegisteredActorCanBeCalled(string $target, string $body): void
    {
        $response = $this->handler()->handle($this->request('PUT', "/actors/{$target}", $body));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_ACTOR_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testAnObjectFactoryMayReplaceTheClassButNotWidenItsRemoteInterface(): void
    {
        $handler = $this->handler(function (DaprAppBuilder $builder): void {
            $services = new ConstructorObjectFactory([
                ActorHandler::class => $this->client->actor,
                LoggerInterface::class => $this->logger,
            ]);
            $builder->objectFactory(new class($services) implements ObjectFactory {
                public function __construct(
                    private readonly ObjectFactory $inner,
                ) {}

                #[\Override]
                public function make(string $class, array $parameters = []): object
                {
                    return $this->inner->make($class === CallbackActor::class ? DecoratedCallbackActor::class : $class, $parameters);
                }
            });
        });

        $replaced = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/whoAmI'));
        $added = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/decorationLabel'));

        self::assertSame('"decorated a1"', (string) $replaced->getBody());
        self::assertSame(404, $added->getStatusCode());
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedCalls(): iterable
    {
        yield 'method' => ['echo', '{not json'];
        yield 'timer without a callback' => ['timer/x', '{"data":1}'];
        yield 'due time of a reminder' => ['remind/wake', '{"dueTime":"zzz"}'];
        yield 'due time of a reminder is a number' => ['remind/wake', '{"dueTime":5}'];
        yield 'period of a reminder is a number' => ['remind/wake', '{"period":5}'];
        yield 'repetitions of a reminder are text' => ['remind/wake', '{"repetitions":"3"}'];
        yield 'period of a reminder' => ['remind/wake', '{"dueTime":"1s","period":"Pxx"}'];
    }

    #[DataProvider('malformedCalls')]
    public function testAMalformedCallAnswers400AndRunsNothing(string $target, string $body): void
    {
        $response = $this->handler()->handle($this->request('PUT', "/actors/CallbackActor/a1/method/{$target}", $body));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
        self::assertSame([], CallbackActor::$log);
    }

    public function testAFailedTurnAnswers500AndLeavesTheStateAsItWas(): void
    {
        $handler = $this->handler(sidecar: [new Response(204), new Response(204), new Response(204)]);

        $response = $handler->handle($this->request('PUT', '/actors/CallbackActor/f1/method/bumpAndFail'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
        self::assertCount(1, $this->logger->errors());
        self::assertSame(['GET'], array_map(
            static fn(RequestInterface $request): string => $request->getMethod(),
            array_column($this->sidecar->history, 'request'),
        ), 'The failed turn loads the state and saves nothing');
        $next = $handler->handle($this->request('PUT', '/actors/CallbackActor/f1/method/bump'));
        self::assertSame('1', (string) $next->getBody());
    }

    #[TestWith([new NotFound('from the app')])]
    #[TestWith([new ActorBusy(new ActorReference('other', 'CallbackActor'))])]
    #[TestWith([new MalformedRequest('from the app')])]
    public function testAnExceptionOfTheActorAnswers500EvenIfItsTypeHasAnotherStatus(\Throwable $exception): void
    {
        CallbackActor::$onRemind = static fn(): never => throw $exception;

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/a1/method/remind/wake', '{}'));

        self::assertSame(500, $response->getStatusCode(), 'The turn has begun, so nobody may take this for a call that was refused');
    }
}
