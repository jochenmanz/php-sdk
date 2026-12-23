<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\Reminder;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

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
    public function testActorConfigListsTheRegisteredActorTypes(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/dapr/config'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['entities' => ['CallbackActor']], $this->json($response));
    }

    public function testActorMethodAnswersExactly200WithTheJsonReturnValue(): void
    {
        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/a1/method/ECHO', '{"k":[1,2]}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"k":[1,2]}', (string) $response->getBody());
    }

    public function testActorIdIsPercentDecodedOnce(): void
    {
        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/a%2Fb%2541/method/whoAmI'));

        self::assertSame('"a\/b%41"', (string) $response->getBody());
    }

    public function testFactoryMayReplaceTheRegisteredClassWithoutExtendingIt(): void
    {
        $handler = $this->handler(function (DaprAppBuilder $builder): void {
            $builder->objectFactory(new class (new \Dapr\Actors\ConstructorObjectFactory([
                ActorHandler::class => $this->getNewActorHandler($this->sidecar->client),
                LoggerInterface::class => $this->logger,
            ])) implements \Dapr\Actors\ObjectFactory {
                public function __construct(
                    private readonly \Dapr\Actors\ObjectFactory $inner,
                ) {}

                #[\Override]
                public function make(string $class, array $parameters = []): object
                {
                    return $this->inner->make($class === CallbackActor::class ? DecoratedCallbackActor::class : $class, $parameters);
                }
            });
        });

        $target = '/actors/CallbackActor/a1/method/';
        $response = $handler->handle($this->request('PUT', $target . 'whoAmI'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('"decorated a1"', (string) $response->getBody());

        $response = $handler->handle($this->request('PUT', $target . 'decorationLabel'));
        self::assertSame(404, $response->getStatusCode());
    }

    public function testRemappedActorTypeRequiresDeactivationBeforeDispatchingToTheNewClass(): void
    {
        $config = new class ([
            'CallbackActor' => CallbackActor::class,
            'DecoratedCallbackActor' => DecoratedCallbackActor::class,
        ], cacheClass: MemoryCache::class, keepActive: true) extends ActorConfig {
            public bool $remapped = false;

            #[\Override]
            public function getActorClass(string $daprType): ?string
            {
                $class = parent::getActorClass($daprType);

                return $this->remapped && $class === CallbackActor::class ? DecoratedCallbackActor::class : $class;
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $builder) => $builder->actorConfig($config));
        $actor = '/actors/CallbackActor/a1';
        $identity = $this->request('PUT', $actor . '/method/whoAmI');

        $original = $handler->handle($identity);
        self::assertSame(200, $original->getStatusCode());
        self::assertSame('"a1"', (string) $original->getBody());

        $config->remapped = true;
        $duringRemap = $handler->handle($identity);
        self::assertSame(404, $duringRemap->getStatusCode());
        self::assertSame('ERR_ACTOR_NOT_FOUND', $this->json($duringRemap)['errorCode']);

        self::assertSame(200, $handler->handle($this->request('DELETE', $actor))->getStatusCode());
        self::assertSame([['deactivate', 'a1']], CallbackActor::$log);

        $replacement = $handler->handle($identity);
        self::assertSame(200, $replacement->getStatusCode());
        self::assertSame('"decorated a1"', (string) $replacement->getBody());
    }

    public function testTimerRunsTheCallbackMethodWithTheTimerData(): void
    {
        $body = '{"callback":"TICK","data":{"n":2},"dueTime":"0h0m1s0ms","period":"0h0m1s0ms"}';

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/t1/method/timer/everySecond', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['tick', ['n' => 2]]], CallbackActor::$log);
    }

    public function testLocalHelperIsOutsideTheActorApiForMethodsAndTimers(): void
    {
        $handler = $this->handler();
        $target = '/actors/CallbackActor/a1/method/';

        $method = $handler->handle($this->request('PUT', $target . 'localLabel'));
        $timer = $handler->handle(
            $this->request('PUT', $target . 'timer/example', '{"callback":"localLabel"}'),
        );

        foreach ([$method, $timer] as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('ERR_ACTOR_NOT_FOUND', $this->json($response)['errorCode']);
        }
    }

    public function testTimerWithoutCallbackIsMalformed(): void
    {
        $response = $this->handler()->handle(
            $this->request('PUT', '/actors/CallbackActor/t1/method/timer/x', '{"data":1}'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
        self::assertSame([], CallbackActor::$log);
    }

    public function testReminderCallsRemindAndAnswersWithAnEmptyBody(): void
    {
        $body = '{"data":{"amount":3},"dueTime":"0h0m1s0ms","period":"0h0m5s0ms"}';

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame([['remind:wake', ['amount' => 3]]], CallbackActor::$log);
    }

    /** @return iterable<string, array{Throwable}> */
    public static function httpExceptions(): iterable
    {
        yield 'malformed request' => [new \Dapr\Exceptions\Http\MalformedRequest('from the app')];
        yield 'unauthorized' => [new \Dapr\Exceptions\Http\Unauthorized('from the app')];
        yield 'not found' => [new \Dapr\Exceptions\Http\NotFound('from the app')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('httpExceptions')]
    public function testAnHttpExceptionFromInsideATurnIsAFailedTurn(Throwable $exception): void
    {
        CallbackActor::$onRemind = static fn() => throw $exception;

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/a1/method/remind/wake', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAReminderRegisteredForATimestampIsDelivered(): void
    {
        $due = null;
        CallbackActor::$onRemind = static function (Reminder $reminder) use (&$due): void {
            $due = $reminder->dueTime;
        };
        $body = '{"data":null,"dueTime":"2020-01-01T10:00:00.5+01:00","period":""}';

        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '0 00:00:00',
            $due?->format('%d %H:%I:%S'),
            'A triggered reminder should have zero dueTime',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableReminders(): iterable
    {
        yield 'due time' => ['{"dueTime":"zzz"}'];
        yield 'period' => ['{"dueTime":"1s","period":"Pxx"}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableReminders')]
    public function testAReminderWithAnUnreadableIntervalIsMalformed(string $body): void
    {
        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
        self::assertSame([], CallbackActor::$log);
    }

    public function testDeactivateAnswers200NotNoContent(): void
    {
        $response = $this->handler()->handle($this->request('DELETE', '/actors/CallbackActor/d1'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['deactivate', 'd1']], CallbackActor::$log);
    }

    public function testUnknownActorTypeAnswers404(): void
    {
        $response = $this->handler()->handle($this->request('PUT', '/actors/Nope/a1/method/echo', '[]'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_ACTOR_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testUnknownAndNonPublicMethodsAnswer404(): void
    {
        $handler = $this->handler();

        foreach (['doesNotExist', 'hidden', '__construct'] as $method) {
            $response = $handler->handle($this->request('PUT', "/actors/CallbackActor/a1/method/{$method}"));

            self::assertSame(404, $response->getStatusCode(), $method);
            self::assertSame('ERR_ACTOR_NOT_FOUND', $this->json($response)['errorCode'], $method);
        }
    }

    public function testMalformedActorBodyAnswers400(): void
    {
        $response = $this->handler()->handle($this->request('PUT', '/actors/CallbackActor/a1/method/echo', '{not json'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
    }

    public function testThrowingActorMethodAnswers500WithoutLeakingInternalsAndRollsStateBack(): void
    {
        $handler = $this->handler(sidecar: [new Response(204), new Response(204), new Response(204)]);

        $response = $handler->handle($this->request('PUT', '/actors/CallbackActor/f1/method/bumpAndFail'));

        self::assertSame(500, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame(['errorCode', 'message'], array_keys($body));
        self::assertSame('ERR_CALLBACK_FAILED', $body['errorCode']);
        self::assertSame('Callback failed', $body['message']);
        self::assertStringNotContainsString('.php', (string) $response->getBody());
        $errors = array_values(array_filter($this->logger->records, static fn(array $r): bool => $r[0] === 'error'));
        self::assertCount(1, $errors);
        self::assertInstanceOf(RuntimeException::class, $errors[0][2]['exception']);
        self::assertSame(['GET'], array_map(
            static fn(array $call): string => $call['request']->getMethod(),
            $this->sidecar->history,
        ), 'Failed turn should only read state without saving');

        $next = $handler->handle($this->request('PUT', '/actors/CallbackActor/f1/method/bump'));
        self::assertSame('1', (string) $next->getBody(), 'Failed increment should be rolled back');
    }

    public function testReminderKeepsStringAndNumericDataAsSent(): void
    {
        $handler = $this->handler();
        $cases = [
            'string' => ['"hello"', 'hello'],
            'numeric-looking string' => ['"123"', '123'],
            'number' => ['123', 123],
            'object' => ['{"amount":3}', ['amount' => 3]],
            'absent' => [null, []],
        ];

        foreach ($cases as $name => [$data, $expected]) {
            CallbackActor::$log = [];
            $body = '{' . ($data === null ? '' : '"data":' . $data . ',') . '"dueTime":"0h0m1s0ms","period":"0h0m5s0ms"}';

            $response = $handler->handle($this->request('PUT', '/actors/CallbackActor/r1/method/remind/wake', $body));

            self::assertSame(200, $response->getStatusCode(), $name);
            self::assertSame([['remind:wake', $expected]], CallbackActor::$log, $name);
        }
    }

    public function testMethodKeepsFalseAndEmptyStringArguments(): void
    {
        $handler = $this->handler();

        $false = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/reflect', 'false'));
        $empty = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/reflect', '""'));
        $zero = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/reflect', '"0"'));

        self::assertSame(['type' => 'bool', 'value' => false], $this->json($false));
        self::assertSame(['type' => 'string', 'value' => ''], $this->json($empty));
        self::assertSame(['type' => 'string', 'value' => '0'], $this->json($zero));
    }

    public function testMethodTreatsAnEmptyBodyAndJsonNullAsNoArgument(): void
    {
        $handler = $this->handler();

        $empty = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/whoAmI', ''));
        $null = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/whoAmI', 'null'));
        $required = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/reflect', 'null'));

        self::assertSame('"a1"', (string) $empty->getBody());
        self::assertSame('"a1"', (string) $null->getBody());
        self::assertSame(500, $required->getStatusCode(), 'Missing required parameter should return 500');
    }

    public function testTimerKeepsFalseAndEmptyStringData(): void
    {
        $handler = $this->handler();
        $timer = static fn(string $data): string => '{"callback":"tick","data":' . $data . ',"dueTime":"0h0m1s0ms","period":"0h0m1s0ms"}';

        foreach (['false', '""', '"0"', '0'] as $data) {
            $response = $handler->handle(
                $this->request('PUT', '/actors/CallbackActor/t1/method/timer/x', $timer($data)),
            );
            self::assertSame(200, $response->getStatusCode(), $data);
        }
        $absent = '{"callback":"tick","dueTime":"0h0m1s0ms","period":"0h0m1s0ms"}';
        $handler->handle($this->request('PUT', '/actors/CallbackActor/t1/method/timer/x', $absent));
        $handler->handle($this->request('PUT', '/actors/CallbackActor/t1/method/timer/x', $timer('null')));

        self::assertSame([['tick', false], ['tick', ''], ['tick', '0'], ['tick', 0], ['tick', null], ['tick', null]], CallbackActor::$log);
    }
}
