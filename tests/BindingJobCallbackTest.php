<?php

declare(strict_types=1);

use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\HandlerResolver;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\Http\NotFound;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

final class RecordingBindingHandler implements InputBindingHandler
{
    /** @var list<BindingEvent> */
    public array $events = [];

    public function __construct(
        private readonly mixed $result = null,
        private readonly ?Throwable $failure = null,
    ) {}

    #[\Override]
    public function handle(BindingEvent $event): mixed
    {
        $this->events[] = $event;

        return $this->failure === null ? $this->result : throw $this->failure;
    }
}

final class RecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $events = [];

    public function __construct(
        private readonly ?Throwable $failure = null,
    ) {}

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->events[] = $event;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}

final class CallbackLogger extends AbstractLogger
{
    /** @var list<array{string, string}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message];
    }

    public function errorCount(): int
    {
        return count(array_filter($this->records, static fn(array $r): bool => $r[0] === 'error'));
    }
}

final class CountingResolver implements HandlerResolver
{
    /** @var list<string> */
    public array $requested = [];

    public function __construct(
        private readonly object $handler,
    ) {}

    #[\Override]
    public function resolve(string $id): object
    {
        $this->requested[] = $id;

        return $this->handler;
    }
}

/**
 * Drives the input-binding and job callbacks with PSR-7 requests shaped like the Dapr 1.19 sidecar's.
 *
 * Request shapes follow dapr/dapr `release-1.19` @ 3bd83f5:
 * - binding probe and event: `pkg/runtime/processor/binding/send.go` (`isAppSubscribedToBinding`,
 *   `sendBindingEventToApp`). The probe is `OPTIONS <route>` and the event `POST <route>`, both with
 *   `Content-Type: application/json`; the component's event metadata travels as headers.
 * - job trigger: `pkg/channel/http/http_channel.go` (`constructJobRequest`). It is `POST /job/<name>` with
 *   `Content-Type: application/json`; the body is the JSON of the job's `google.protobuf.Value`, the trimmed raw
 *   bytes of any other payload, or empty when the job has no data.
 */
class BindingJobCallbackTest extends TestCase
{
    private CallbackLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new CallbackLogger();
    }


    public function testTheProbeOfARegisteredBindingAnswers200(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', new RecordingBindingHandler()));

        $response = $handler->handle($this->request('OPTIONS', '/cron', '', ['Content-Type' => 'application/json']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testTheProbeOfAnUnregisteredPathIsNotAnswered(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', new RecordingBindingHandler()));

        $response = $handler->handle($this->request('OPTIONS', '/queue'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testTheProbeOfAnUnregisteredPathGoesToTheFallback(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->binding('cron', new RecordingBindingHandler())->fallback(new class implements RequestHandlerInterface {
                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(404, [], 'the app has no such route');
                }
            });
        });

        $response = $handler->handle($this->request('OPTIONS', '/queue'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('the app has no such route', (string) $response->getBody());
    }

    public function testACustomRouteIsHonouredForTheProbeAndTheEvent(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding, '/bindings/cron'));

        self::assertSame(200, $handler->handle($this->request('OPTIONS', '/bindings/cron'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('POST', '/bindings/cron', '{}'))->getStatusCode());
        self::assertCount(1, $binding->events);
        self::assertSame('cron', $binding->events[0]->name, 'Event should carry the binding name, not its route');

        self::assertSame(404, $handler->handle($this->request('OPTIONS', '/cron'))->getStatusCode());
        self::assertSame(404, $handler->handle($this->request('POST', '/cron', '{}'))->getStatusCode());
    }

    public function testTheRouteTableListsTheProbeAndTheEventOfEachBinding(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->binding('cron', new RecordingBindingHandler());
            $b->binding('queue', new RecordingBindingHandler(), '/bindings/queue');
        });

        $routes = array_map(
            static fn($route): string => implode('|', $route->methods) . ' ' . $route->path,
            $handler->routes(),
        );

        self::assertContains('OPTIONS /cron', $routes);
        self::assertContains('POST /cron', $routes);
        self::assertContains('OPTIONS /bindings/queue', $routes);
        self::assertContains('POST /bindings/queue', $routes);
    }

    public function testAnotherMethodOnABindingRouteIsNotAllowed(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', new RecordingBindingHandler()));

        $response = $handler->handle($this->request('GET', '/cron'));

        self::assertSame(405, $response->getStatusCode());
        self::assertEqualsCanonicalizing(['OPTIONS', 'POST'], explode(', ', $response->getHeaderLine('Allow')));
    }


    public function testTheEventCarriesTheDecodedBodyTheRawBodyTheContentTypeAndTheHeaders(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('orders-queue', $binding));
        $body = '{"orderId":42,"items":["a","b"]}';

        $response = $handler->handle($this->request('POST', '/orders-queue', $body, [
            'Content-Type' => 'application/json',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'tracestate' => 'dapr=1',
            'dapr-api-token' => 's3cret',
            // Component event metadata arrives as headers, for example a queue's message attributes.
            'partition' => '3',
            'X-Tenant' => 'acme',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertCount(1, $binding->events);

        $event = $binding->events[0];
        self::assertSame('orders-queue', $event->name);
        self::assertSame(['orderId' => 42, 'items' => ['a', 'b']], $event->data);
        self::assertSame($body, $event->body);
        self::assertSame('application/json', $event->contentType);
        self::assertSame('3', $event->metadata['partition']);
        self::assertSame('acme', $event->metadata['X-Tenant']);
        self::assertSame('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', $event->metadata['traceparent']);
        self::assertArrayNotHasKey(
            'dapr-api-token',
            $event->metadata,
            'Sidecar API token must not be exposed to app code',
        );
    }

    public function testABodyThatIsNotJsonReachesTheHandlerAsTheRawString(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding));

        $response = $handler->handle($this->request('POST', '/cron', 'plain text, not {json}', [
            'Content-Type' => 'application/json',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('plain text, not {json}', $binding->events[0]->data);
        self::assertSame('plain text, not {json}', $binding->events[0]->body);
    }

    public function testAJsonScalarBodyIsDecoded(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding));

        $handler->handle($this->request('POST', '/cron', '"tick"'));
        $handler->handle($this->request('POST', '/cron', '17'));

        self::assertSame('tick', $binding->events[0]->data);
        self::assertSame(17, $binding->events[1]->data);
    }

    public function testAnEmptyBodyIsTheEmptyString(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding));

        $response = $handler->handle($this->request('POST', '/cron'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $binding->events[0]->data);
        self::assertSame('', $binding->events[0]->body);
        self::assertNull($binding->events[0]->contentType);
    }

    public function testANonNullReturnValueIsTheJsonResponseBody(): void
    {
        // The AppResponse shape from the binding docs. Dapr 1.19 reads this body on HTTP but does not execute `state`
        // or `to`; the test only proves the handler's return value reaches the response unchanged.
        $appResponse = [
            'storeName' => 'statestore',
            'state' => [['key' => 'last', 'value' => 'tick']],
            'to' => ['queue'],
            'concurrency' => 'parallel',
            'data' => ['forwarded' => true],
        ];
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding(
            'cron',
            static fn(BindingEvent $event): array => $appResponse,
        ));

        $response = $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame($appResponse, $this->json($response));
    }

    public function testAFalsyButNonNullReturnValueIsStillTheBody(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', new RecordingBindingHandler(false)));

        $response = $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame('false', (string) $response->getBody());
    }

    public function testAThrowingBindingHandlerAnswers500WithTheCallbackFailedBody(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding(
            'cron',
            new RecordingBindingHandler(failure: new RuntimeException('database is down')),
        ));

        $response = $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
        self::assertSame(1, $this->logger->errorCount());
    }

    public function testAHandlerExceptionWithAnHttpMeaningStillAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding(
            'cron',
            new RecordingBindingHandler(failure: new NotFound('no such order')),
        ));

        $response = $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Must return 500 rather than 404 so the sidecar treats the event as failed',
        );
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAResolvedObjectThatIsNotABindingHandlerAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->handlerResolver(new CountingResolver(new stdClass()))
            ->binding('cron', 'not.a.binding.handler'));

        $response = $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAStringBindingHandlerIsResolvedLazilyAndExactlyOnce(): void
    {
        $binding = new RecordingBindingHandler();
        $resolver = new CountingResolver($binding);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->handlerResolver($resolver)
            ->binding('cron', 'cron.handler'));

        $handler->handle($this->request('OPTIONS', '/cron'));
        self::assertSame([], $resolver->requested, 'OPTIONS probe must not resolve the handler');

        $handler->handle($this->request('POST', '/cron', '{}'));
        $handler->handle($this->request('POST', '/cron', '{}'));

        self::assertSame(['cron.handler'], $resolver->requested);
        self::assertCount(2, $binding->events);
    }


    public function testABindingCannotTakeAReservedPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static fn(DaprAppBuilder $b) => $b->binding('health', new RecordingBindingHandler(), '/healthz'));
    }

    public function testARouteWithoutALeadingSlashIsTheSameRouteWithOne(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding, 'bindings/cron'));

        self::assertSame(200, $handler->handle($this->request('OPTIONS', '/bindings/cron'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('POST', '/bindings/cron', '{}'))->getStatusCode());
        self::assertCount(1, $binding->events);
    }

    public function testASlashlessRouteCollidesWithTheSameRouteWrittenWithASlash(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->binding('first', new RecordingBindingHandler(), 'cron');
            $b->binding('second', new RecordingBindingHandler(), '/cron');
        });
    }

    public function testASlashlessRouteCollidesWithTheDefaultRouteOfAnotherBinding(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->binding('cron', new RecordingBindingHandler());
            $b->binding('other', new RecordingBindingHandler(), 'cron');
        });
    }

    public function testASlashlessRouteCannotTakeAReservedPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static fn(DaprAppBuilder $b) => $b->binding('health', new RecordingBindingHandler(), 'healthz'));
    }

    public function testTwoBindingsCannotShareARoute(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->binding('first', new RecordingBindingHandler(), '/shared');
            $b->binding('second', new RecordingBindingHandler(), '/shared');
        });
    }

    public function testABindingCannotTakeATopicRoute(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'orders', '/orders'), static fn(TopicEvent $event): null => null);
            $b->binding('orders', new RecordingBindingHandler());
        });
    }

    public function testRegistrationsAreReadWhenTheHandlerIsBuilt(): void
    {
        $callbacks = new AppCallbacks();
        $handler = new DaprAppBuilder()->logger($this->logger)->callbacks($callbacks)->build();

        $callbacks->binding('late', new RecordingBindingHandler());
        $callbacks->job('late', new RecordingJobHandler());

        self::assertSame(404, $handler->handle($this->request('OPTIONS', '/late'))->getStatusCode());
        self::assertSame(404, $handler->handle($this->request('POST', '/job/late'))->getStatusCode());
    }

    public function testReplacingTheRegistryAfterARegistrationIsRejected(): void
    {
        $builder = new DaprAppBuilder()->job('nightly', static fn() => null);

        $this->expectException(\Dapr\Exceptions\IllegalStateTransition::class);
        $this->expectExceptionMessage('callbacks() must be called before');
        $builder->callbacks(new \Dapr\AppCallback\AppCallbacks());
    }

    public function testTheRegistryTakesBindingsAndJobsDirectly(): void
    {
        $binding = new RecordingBindingHandler();
        $job = new RecordingJobHandler();
        $callbacks = new AppCallbacks()
            ->binding('cron', $binding, '/bindings/cron')
            ->job('nightly', $job)
            ->anyJob(static fn(JobEvent $event) => null);
        $handler = new DaprAppBuilder()->logger($this->logger)->callbacks($callbacks)->build();

        $handler->handle($this->request('POST', '/bindings/cron', '{}'));
        $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertCount(1, $binding->events);
        self::assertCount(1, $job->events);
    }


    public function testANamedJobReceivesItsDecodedDataAndRawBody(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));
        // The sidecar sends the JSON of the job's google.protobuf.Value.
        $body = '{"task":"cleanup","retries":3,"dryRun":false}';

        $response = $handler->handle($this->request('POST', '/job/nightly', $body, [
            'Content-Type' => 'application/json',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'dapr-api-token' => 's3cret',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertCount(1, $job->events);
        self::assertSame('nightly', $job->events[0]->name);
        self::assertSame(['task' => 'cleanup', 'retries' => 3, 'dryRun' => false], $job->events[0]->data);
        self::assertSame($body, $job->events[0]->body);
    }

    public function testAScalarValueBodyIsDecoded(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $handler->handle($this->request('POST', '/job/nightly', '"sweep"'));
        $handler->handle($this->request('POST', '/job/nightly', '[1,2]'));

        self::assertSame('sweep', $job->events[0]->data);
        self::assertSame([1, 2], $job->events[1]->data);
    }

    public function testAJobWithoutDataArrivesWithAnEmptyBodyAndNullData(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $response = $handler->handle($this->request('POST', '/job/nightly', '', ['Content-Type' => 'application/json']));

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($job->events[0]->data);
        self::assertSame('', $job->events[0]->body);
    }

    public function testAJobBodyThatIsNotJsonReachesTheHandlerAsTheRawString(): void
    {
        // Any payload that is not a google.protobuf.Value is sent as raw bytes, still labelled application/json.
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $response = $handler->handle($this->request('POST', '/job/nightly', 'rebuild the index', [
            'Content-Type' => 'application/json',
        ]));

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Must return 200 rather than 400 for non-JSON payloads',
        );
        self::assertSame('rebuild the index', $job->events[0]->data);
        self::assertSame('rebuild the index', $job->events[0]->body);
    }

    public function testTheNamedHandlerWinsOverTheCatchAll(): void
    {
        $named = new RecordingJobHandler();
        $catchAll = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($named, $catchAll): void {
            $b->anyJob($catchAll)->job('nightly', $named);
        });

        $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertCount(1, $named->events);
        self::assertSame([], $catchAll->events);
    }

    public function testTheCatchAllHandlesAJobWithoutANamedHandler(): void
    {
        $named = new RecordingJobHandler();
        $catchAll = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($named, $catchAll): void {
            $b->job('nightly', $named)->anyJob($catchAll);
        });

        $response = $handler->handle($this->request('POST', '/job/weekly', '{"week":46}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $named->events);
        self::assertSame('weekly', $catchAll->events[0]->name);
        self::assertSame(['week' => 46], $catchAll->events[0]->data);
    }

    public function testAJobWithoutAnyHandlerAnswers404JobHandlerNotFound(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', new RecordingJobHandler()));

        $response = $handler->handle($this->request('POST', '/job/weekly', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ERR_JOB_HANDLER_NOT_FOUND', $this->json($response)['errorCode']);
        self::assertStringContainsString('weekly', $this->json($response)['message']);
        self::assertSame(
            1,
            $this->logger->errorCount(),
            'Missing job handler must be logged because the scheduler drops the trigger without retrying',
        );
    }

    public function testJobsAreServedWhenNoHandlerIsRegistered(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_JOB_HANDLER_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testAThrowingJobHandlerAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job(
            'nightly',
            new RecordingJobHandler(new RuntimeException('disk full')),
        ));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
        self::assertSame(1, $this->logger->errorCount());
    }

    public function testAJobHandlerExceptionWithAnHttpMeaningStillAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob(new RecordingJobHandler(new NotFound('gone'))));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Must return 500 rather than 404 so the scheduler applies the retry policy',
        );
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAJobNameWithPercentEncodedCharactersReachesTheHandlerDecoded(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob($job));

        $handler->handle($this->request('POST', '/job/nightly%20report', '{}'));
        $handler->handle($this->request('POST', '/job/caf%C3%A9', '{}'));

        self::assertSame('nightly report', $job->events[0]->name);
        self::assertSame('café', $job->events[1]->name);
    }

    public function testADecodedJobNameFindsItsNamedHandler(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly report', $job));

        $handler->handle($this->request('POST', '/job/nightly%20report', '{}'));

        self::assertCount(1, $job->events);
    }

    public function testAStringJobHandlerIsResolvedLazilyAndExactlyOnce(): void
    {
        $job = new RecordingJobHandler();
        $resolver = new CountingResolver($job);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->handlerResolver($resolver)
            ->job('nightly', 'nightly.handler'));
        self::assertSame([], $resolver->requested, 'Handler must not resolve at build time');

        $handler->handle($this->request('POST', '/job/nightly', '{}'));
        $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(['nightly.handler'], $resolver->requested);
        self::assertCount(2, $job->events);
    }

    public function testAStringCatchAllIsResolvedOnceAcrossJobNames(): void
    {
        $job = new RecordingJobHandler();
        $resolver = new CountingResolver($job);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->handlerResolver($resolver)->anyJob('any.job'));

        $handler->handle($this->request('POST', '/job/a', '{}'));
        $handler->handle($this->request('POST', '/job/b', '{}'));

        self::assertSame(['any.job'], $resolver->requested);
        self::assertSame(['a', 'b'], array_map(static fn(JobEvent $e): string => $e->name, $job->events));
    }

    public function testAResolvedObjectThatIsNotAJobHandlerAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->handlerResolver(new CountingResolver(new stdClass()))
            ->job('nightly', 'not.a.job.handler'));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAResolverFailureAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->handlerResolver(new class implements HandlerResolver {
                #[\Override]
                public function resolve(string $id): object
                {
                    throw new RuntimeException("unknown service {$id}");
                }
            })
            ->job('nightly', 'missing.service'));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Callback failed', $this->json($response)['message']);
    }

    public function testOnlyPostTriggersAJob(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob(new RecordingJobHandler()));

        $response = $handler->handle($this->request('GET', '/job/nightly'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unroutableJobNames(): array
    {
        return [
            'slash splits the path' => ['group/nightly'],
            'leading slash is stripped by the sidecar' => ['/nightly'],
            'percent is read as an escape' => ['100%done'],
            'encoded slash' => ['a%2Fb'],
            'question mark starts the query' => ['nightly?x=1'],
            'hash starts the fragment' => ['nightly#top'],
            'dot segment' => ['.'],
            'dot-dot segment' => ['..'],
            'empty name' => [''],
            'control character' => ["night\nly"],
        ];
    }

    #[DataProvider('unroutableJobNames')]
    public function testAJobNameThatCannotArriveAsOnePathSegmentIsRejectedWhenTheHandlerIsBuilt(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be routed');

        $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, new RecordingJobHandler()));
    }

    /**
     * @return array<string, array{string, string}> job name => path the sidecar sends
     */
    public static function routableJobNames(): array
    {
        return [
            'plain' => ['nightly-report_2', '/job/nightly-report_2'],
            'dots inside the name' => ['report.v2', '/job/report.v2'],
            'space is escaped by the HTTP client' => ['nightly report', '/job/nightly%20report'],
            'non-ASCII is escaped by the HTTP client' => ['café', '/job/caf%C3%A9'],
            'colon and at sign' => ['team:nightly@eu', '/job/team:nightly@eu'],
        ];
    }

    #[DataProvider('routableJobNames')]
    public function testAJobNameThatArrivesAsOnePathSegmentReachesItsNamedHandler(string $name, string $path): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, $job));

        $response = $handler->handle($this->request('POST', $path, '{}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($name, $job->events[0]->name);
    }

    public function testTwoHandlersForOneJobNameAreRejectedWhenTheHandlerIsBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nightly');

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->job('nightly', new RecordingJobHandler());
            $b->job('nightly', new RecordingJobHandler());
        });
    }

    public function testTwoCatchAllHandlersAreRejectedWhenTheHandlerIsBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->anyJob(new RecordingJobHandler());
            $b->anyJob(new RecordingJobHandler());
        });
    }

    public function testBindingsAndJobsServeSideBySideAcrossRepeatedRequests(): void
    {
        $binding = new RecordingBindingHandler();
        $job = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($binding, $job): void {
            $b->binding('cron', $binding)->job('nightly', $job);
        });

        for ($i = 1; $i <= 2; ++$i) {
            self::assertSame(200, $handler->handle($this->request('OPTIONS', '/cron'))->getStatusCode());
            self::assertSame(200, $handler->handle($this->request('POST', '/cron', (string) $i))->getStatusCode());
            self::assertSame(200, $handler->handle($this->request('POST', '/job/nightly', (string) $i))->getStatusCode());
        }

        self::assertSame([1, 2], array_map(static fn(BindingEvent $e): mixed => $e->data, $binding->events));
        self::assertSame([1, 2], array_map(static fn(JobEvent $e): mixed => $e->data, $job->events));
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     */
    private function handler(?callable $configure = null): DaprAppHandler
    {
        $builder = new DaprAppBuilder()->logger($this->logger);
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
     * @return array<array-key, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
