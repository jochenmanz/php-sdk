<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\Reminder;
use Dapr\AppCallback\CallbackRoute;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\ResponseMiddleware;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class CallbackActorState extends ActorState
{
    public int $count = 0;
}

interface CallbackEcho
{
    public function echo(array $value): array;
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface CallbackActorApi extends CallbackEcho
{
    public function reflect(bool|string $value): array;

    public function whoAmI(): string;

    public function bump(): int;

    public function bumpAndFail(): never;

    public function fail(): never;

    public function relay(): mixed;

    public function tick(mixed $data = null): void;
}

class CallbackActor extends AbstractActor implements CallbackActorApi
{
    /** @var list<array{string, mixed}> */
    public static array $log = [];

    /** @var (Closure(Reminder): mixed)|null */
    public static ?Closure $onRemind = null;

    public function __construct(
        protected string $id,
        private readonly CallbackActorState $state,
        private readonly ActorHandler $actors,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'CallbackActor';
    }

    public function echo(array $value): array
    {
        return $value;
    }

    public function reflect(bool|string $value): array
    {
        return ['type' => get_debug_type($value), 'value' => $value];
    }

    public function whoAmI(): string
    {
        return $this->id;
    }

    public function bump(): int
    {
        return ++$this->state->count;
    }

    public function bumpAndFail(): never
    {
        $this->state->count++;

        throw new RuntimeException('boom');
    }

    public function fail(): never
    {
        throw new RuntimeException('boom');
    }

    public function relay(): mixed
    {
        return $this->actors->invoke('POST', new ActorReference('other', 'CallbackActor'), 'whoAmI', as: 'string');
    }

    public function tick(mixed $data = null): void
    {
        self::$log[] = ['tick', $data];
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
        if (self::$onRemind !== null) {
            (self::$onRemind)($data);
        }
        self::$log[] = ['remind:' . $name, $data->data];
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$log[] = ['deactivate', $this->id];
    }

    public function localLabel(): string
    {
        return 'local';
    }

    protected function hidden(): string
    {
        return 'secret';
    }
}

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

class BrokenHealth extends HealthCheck
{
    #[\Override]
    public function doHealthCheck(): bool
    {
        return false;
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

final class AddHeader implements ResponseMiddleware
{
    #[\Override]
    public function response(ResponseInterface $response): ResponseInterface
    {
        return $response->withHeader('X-Test', 'seen');
    }
}

class DaprAppHandlerTest extends DaprTests
{
    private ?MockedHttpClientContainer $sidecar = null;

    private RecordingLogger $logger;

    private ReentrancyTokenContext $context;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        CallbackActor::$log = [];
        CallbackActor::$onRemind = null;
        $this->logger = new RecordingLogger();
        $this->context = new ReentrancyTokenContext();
    }

    #[\Override]
    public function tearDown(): void
    {
        putenv('APP_API_TOKEN');
        parent::tearDown();
    }

    public function testZeroApiTokenRequiresAMatchingHeader(): void
    {
        $previous = getenv('APP_API_TOKEN');
        putenv('APP_API_TOKEN=0');
        try {
            $handler = $this->handler();
            foreach ([[], ['dapr-api-token' => 'wrong']] as $headers) {
                self::assertSame(
                    401,
                    $handler->handle($this->request('GET', '/dapr/config', '', $headers))->getStatusCode(),
                );
            }
            self::assertSame(200, $handler->handle($this->request('GET', '/healthz', '', [
                'dapr-api-token' => '0',
            ]))->getStatusCode());
        } finally {
            putenv($previous === false ? 'APP_API_TOKEN' : 'APP_API_TOKEN=' . $previous);
        }
    }

    public function testActorConfigListsTheRegisteredActorTypes(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/dapr/config'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['entities' => ['CallbackActor']], $this->json($response));
    }

    public function testHealthAnswers200WhenHealthyAnd503WhenNot(): void
    {
        self::assertSame(200, $this->handler()->handle($this->request('GET', '/healthz'))->getStatusCode());
        self::assertSame(
            503,
            $this->handler(fn(DaprAppBuilder $b) => $b->healthCheck(new BrokenHealth()))
                ->handle($this->request('GET', '/healthz'))
                ->getStatusCode(),
        );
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

    public function testAThrowingResponseMiddlewareAnswers500(): void
    {
        $broken = new class implements ResponseMiddleware {
            public function response(ResponseInterface $response): ResponseInterface
            {
                throw new RuntimeException('secret detail');
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new Tracing()],
            responseMiddleware: [$broken, new AddHeader()],
        )));

        $response = $handler->handle($this->request('GET', '/healthz', headers: ['traceparent' => '00-abc-def-01']));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
        self::assertStringNotContainsString('secret detail', (string) $response->getBody());
        self::assertSame('00-abc-def-01', $response->getHeaderLine('traceparent'));
        self::assertSame('seen', $response->getHeaderLine('X-Test'), 'Remaining response middleware should still run');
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

    public function testUnmatchedPathAnswers404Json(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/nothing/here'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ERR_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testMethodMismatchAnswers405WithAllowAndNoFallback(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/healthz'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertSame('ERR_METHOD_NOT_ALLOWED', $this->json($response)['errorCode']);
    }

    public function testTrailingSlashAndQueryStringFollowTheExactMatchingRules(): void
    {
        $handler = $this->handler();

        self::assertSame(404, $handler->handle($this->request('GET', '/healthz/'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz?probe=1'))->getStatusCode());
    }

    public function testFallbackServesUnmatchedPathsAndMethodMismatches(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(202, [], $request->getMethod() . ' ' . $request->getUri()->getPath());
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));

        $unmatched = $handler->handle($this->request('GET', '/orders'));
        $mismatch = $handler->handle($this->request('POST', '/healthz'));

        self::assertSame(202, $unmatched->getStatusCode());
        self::assertSame('GET /orders', (string) $unmatched->getBody());
        self::assertSame('POST /healthz', (string) $mismatch->getBody());
        self::assertSame(
            'application/json',
            $unmatched->getHeaderLine('Content-Type'),
            'Response middleware should run on fallback responses',
        );
    }

    public function testExceptionInTheFallbackIsMappedLikeAnyOtherFailure(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException("app failure \xFF");
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/x'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
    }

    public function testDeliberateErrorWithInvalidUtf8StillAnswersWithJson(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Dapr\Exceptions\Http\MalformedRequest("Invalid name: \xFF");
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/x'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'errorCode' => 'ERR_MALFORMED_REQUEST',
            'message' => "Invalid name: \u{FFFD}",
        ], $this->json($response));
    }

    public function testNotFoundThrownByTheFallbackAnswers404WithTheJsonErrorBody(): void
    {
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Dapr\Exceptions\Http\NotFound('no such order');
            }
        };

        $response = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback))->handle($this->request('GET', '/orders/7'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['errorCode' => 'ERR_NOT_FOUND', 'message' => 'no such order'], $this->json($response));
    }

    public function testApiTokenIsEnforcedOnEveryRouteIncludingFallbackExceptHealth(): void
    {
        putenv('APP_API_TOKEN=s3cret');
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));

        // The sidecar's app health check sends no token
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
        foreach (['/dapr/config', '/anything'] as $path) {
            $denied = $handler->handle($this->request('GET', $path));
            self::assertSame(401, $denied->getStatusCode(), $path);
            self::assertSame('ERR_UNAUTHORIZED', $this->json($denied)['errorCode'], $path);

            $wrong = $handler->handle($this->request('GET', $path, headers: ['dapr-api-token' => 'wrong']));
            self::assertSame(401, $wrong->getStatusCode(), $path);

            $allowed = $handler->handle($this->request('GET', $path, headers: ['dapr-api-token' => 's3cret']));
            self::assertSame(200, $allowed->getStatusCode(), $path);
        }
    }

    public function testTraceHeadersAreEchoedOnSuccessErrorsFallbackAndRejectedRequests(): void
    {
        $trace = ['traceparent' => '00-abc-def-01', 'tracestate' => 'a=b'];
        $fallback = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->fallback($fallback));
        $noFallback = $this->handler();
        $cases = [
            'success' => $handler->handle($this->request('GET', '/healthz', headers: $trace)),
            'fallback' => $handler->handle($this->request('GET', '/other', headers: $trace)),
            'not found' => $noFallback->handle($this->request('GET', '/other', headers: $trace)),
            'actor failure' => $noFallback->handle(
                $this->request('PUT', '/actors/CallbackActor/a1/method/fail', headers: $trace),
            ),
        ];
        putenv('APP_API_TOKEN=s3cret');
        $cases['unauthorized'] = $noFallback->handle($this->request('GET', '/healthz', headers: $trace));

        foreach ($cases as $name => $response) {
            self::assertSame('00-abc-def-01', $response->getHeaderLine('traceparent'), $name);
            self::assertSame('a=b', $response->getHeaderLine('tracestate'), $name);
        }
    }

    public function testResponseMiddlewareRunsOnErrorResponses(): void
    {
        $handler = $this->handler(fn(DaprAppBuilder $b) => $b->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new TokenAuth()],
            responseMiddleware: [new AddHeader()],
        )));

        self::assertSame('seen', $handler->handle($this->request('GET', '/nothing'))->getHeaderLine('X-Test'));
        self::assertSame(
            'seen',
            $handler->handle($this->request('PUT', '/actors/CallbackActor/a/method/fail'))->getHeaderLine('X-Test'),
        );
        putenv('APP_API_TOKEN=s3cret');
        self::assertSame('seen', $handler->handle($this->request('GET', '/healthz'))->getHeaderLine('X-Test'));
    }

    public function testReentrancyIdIsForwardedToOutboundActorCallsOfThatRequestOnly(): void
    {
        $handler = $this->handler(sidecar: [
            new Response(200, [], '"other"'),
            new Response(200, [], '"other"'),
            new Response(200, [], '"other"'),
        ]);

        $withId = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $without = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/relay'));

        self::assertSame(200, $withId->getStatusCode());
        self::assertSame(200, $without->getStatusCode());
        self::assertSame(['turn-1'], $this->sidecar->history[0]['request']->getHeader('Dapr-Reentrancy-Id'));
        self::assertFalse($this->sidecar->history[1]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testReentrancyIdDoesNotSurviveARequestThatThrew(): void
    {
        $handler = $this->handler(sidecar: [new Response(200, [], '"other"')]);

        $failed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $after = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/relay'));

        self::assertSame(500, $failed->getStatusCode());
        self::assertSame(200, $after->getStatusCode());
        self::assertCount(1, $this->sidecar->history);
        self::assertFalse($this->sidecar->history[0]['request']->hasHeader('Dapr-Reentrancy-Id'));
    }

    public function testReentrancyContextIsClearedWhenAuthRejectsBeforeTheActorTokenMiddleware(): void
    {
        $this->context->setToken(['left-over']);
        $handler = $this->handler();
        putenv('APP_API_TOKEN=s3cret');

        $response = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse($this->context->hasToken());
    }

    public function testOneHandlerServesConsecutiveRequestsWithoutLeakingState(): void
    {
        $handler = $this->handler();

        $first = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['traceparent' => '00-abc-def-01'],
        ));
        $second = $handler->handle($this->request('PUT', '/actors/CallbackActor/a1/method/whoAmI'));
        $third = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(500, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('"a1"', (string) $second->getBody());
        self::assertFalse($second->hasHeader('traceparent'));
        self::assertSame(200, $third->getStatusCode());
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

    public function testReplacementClientForwardsReentrancyIdAndIsClearedAfterAFailure(): void
    {
        $context = new ReentrancyTokenContext();
        $this->sidecar = $this->getHttpClientStack([new Response(200, [], '"other"')]);
        $client = $this->daprClientWith(new ActorHandler(new \Dapr\Client\Transport\GuzzleTransport($this->sidecar->client), $context));
        $handler = new DaprAppBuilder()
            ->actorConfig(new ActorConfig(['CallbackActor' => CallbackActor::class], cacheClass: MemoryCache::class, keepActive: true))
            ->daprClient($client)
            ->build();

        $relayed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $failed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['Dapr-Reentrancy-Id' => 'turn-2'],
        ));

        self::assertSame(200, $relayed->getStatusCode());
        self::assertSame(['turn-1'], $this->sidecar->history[0]['request']->getHeader('Dapr-Reentrancy-Id'));
        self::assertSame(500, $failed->getStatusCode());
        self::assertFalse($context->hasToken());
    }

    public function testBuildRejectsAReplacementClientWithoutAReentrancyContext(): void
    {
        $client = $this->daprClientWith(new ActorHandler(new \Dapr\Client\Transport\GuzzleTransport($this->getHttpClientStack()->client)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a ReentrancyTokenContext');

        new DaprAppBuilder()->daprClient($client)->build();
    }

    public function testBuildRejectsAContextThatDiffersFromTheReplacementClients(): void
    {
        $client = $this->daprClientWith(
            new ActorHandler(new \Dapr\Client\Transport\GuzzleTransport($this->getHttpClientStack()->client), new ReentrancyTokenContext()),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('differs from the context');

        new DaprAppBuilder()->daprClient($client)->reentrancyTokenContext(new ReentrancyTokenContext())->build();
    }

    public function testBuildRejectsActorTokenMiddlewareWithAnotherContext(): void
    {
        $builder = new DaprAppBuilder()->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new ActorToken(new ReentrancyTokenContext())],
        ));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ActorToken');

        $builder->build();
    }

    public function testBuildAcceptsActorTokenMiddlewareThatSharesTheContext(): void
    {
        $context = new ReentrancyTokenContext();
        $handler = new DaprAppBuilder()
            ->reentrancyTokenContext($context)
            ->middleware(new HttpMiddlewareConfiguration(requestMiddleware: [new ActorToken($context)]))
            ->build();

        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    public function testBuildRejectsTwoReplacementClients(): void
    {
        $context = new ReentrancyTokenContext();
        $actors = new ActorHandler(new \Dapr\Client\Transport\GuzzleTransport($this->getHttpClientStack()->client), $context);

        $this->expectException(LogicException::class);

        new DaprAppBuilder()
            ->daprClient($this->daprClientWith($actors))
            ->httpClient($this->getHttpClientStack()->client)
            ->build();
    }

    public function testRoutesAreTheHandlersOwnTableWithLiteralPathsFirst(): void
    {
        $routes = $this->handler()->routes();

        $described = array_map(static fn(CallbackRoute $r): string => implode('|', $r->methods) . ' ' . $r->path, $routes);
        self::assertEqualsCanonicalizing([
            'GET /dapr/config',
            'GET /healthz',
            'GET /dapr/subscribe',
            'DELETE /actors/{actorType}/{actorId}',
            'PUT /actors/{actorType}/{actorId}/method/{method}',
            'PUT /actors/{actorType}/{actorId}/method/timer/{name}',
            'PUT /actors/{actorType}/{actorId}/method/remind/{name}',
            'POST /job/{name}',
        ], $described);
        self::assertSame(['GET /dapr/config', 'GET /healthz', 'GET /dapr/subscribe'], array_slice($described, 0, 3));
    }

    public function testBuilderDefaultsHostAStatefulActorWithoutExtraWiring(): void
    {
        $this->sidecar = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = new DaprAppBuilder()
            ->actors(['CallbackActor' => CallbackActor::class])
            ->httpClient($this->sidecar->client)
            ->build();
        $actorId = 'builder-' . bin2hex(random_bytes(4));

        try {
            $response = $handler->handle($this->request('PUT', "/actors/CallbackActor/{$actorId}/method/bump"));
        } finally {
            self::removeFileCache($actorId);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', (string) $response->getBody());
        self::assertSame("/v1.0/actors/CallbackActor/{$actorId}/state", $this->sidecar->history[1]['request']->getUri()->getPath());
    }

    public function testBuilderBuildsWithAllDefaultsAndNoSidecar(): void
    {
        $handler = new DaprAppBuilder()->build();

        $config = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(200, $config->getStatusCode());
        self::assertSame(['entities' => []], $this->json($config));
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    private function daprClientWith(ActorHandler $actors): DaprClient
    {
        return new DaprClient(
            state: $this->createStub(StateHandler::class),
            actor: $actors,
            pubsub: $this->createStub(PubSubHandler::class),
            secret: $this->createStub(SecretsHandler::class),
            binding: $this->createStub(BindingHandler::class),
            invoke: $this->createStub(InvokeHandler::class),
            sidecar: $this->createStub(SidecarHandler::class),
            workflow: $this->createStub(WorkflowHandler::class),
            configuration: $this->createStub(ConfigurationHandler::class),
            lock: $this->createStub(LockHandler::class),
            metadata: $this->createStub(MetadataHandler::class),
            jobs: $this->createStub(\Dapr\Client\Handlers\JobsHandler::class),
            crypto: $this->createStub(\Dapr\Client\Handlers\CryptoHandler::class),
            conversation: $this->createStub(\Dapr\Client\Handlers\ConversationHandler::class),
            binaryStore: $this->createStub(\Dapr\Client\Handlers\BinaryStoreHandler::class),
            search: $this->createStub(\Dapr\Client\Handlers\SearchHandler::class),
            vector: $this->createStub(\Dapr\Client\Handlers\VectorHandler::class),
        );
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     * @param list<Response> $sidecar
     */
    private function handler(?callable $configure = null, array $sidecar = []): DaprAppHandler
    {
        $this->sidecar = $this->getHttpClientStack($sidecar);
        $context = $this->context;
        $builder = new DaprAppBuilder()
            ->actorConfig(new ActorConfig(['CallbackActor' => CallbackActor::class], cacheClass: MemoryCache::class, keepActive: true))
            ->httpClient($this->sidecar->client)
            ->reentrancyTokenContext($context)
            ->logger($this->logger)
            ->middleware(new HttpMiddlewareConfiguration(
                requestMiddleware: [new Tracing(), new TokenAuth(), new ActorToken($context)],
                responseMiddleware: [new ApplicationJson(), new ActorToken($context)],
            ));
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, string $body = '', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $path, $headers, $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function removeFileCache(string $actorId): void
    {
        $cache = new \Dapr\Actors\Cache\FileCache(new ActorReference($actorId, 'CallbackActor'), 'cleanup');
        $cache->clearActor('CallbackActor', $actorId);
    }
}
