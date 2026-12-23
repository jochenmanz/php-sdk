<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\Http\NotFound;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\CountingResolver;
use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;

final class InputBindingTest extends CallbackTestCase
{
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
        $builder = new DaprAppBuilder()->logger($this->logger);
        $handler = $builder->build();

        $builder->binding('late', new RecordingBindingHandler());
        $builder->job('late', new RecordingJobHandler());

        self::assertSame(404, $handler->handle($this->request('OPTIONS', '/late'))->getStatusCode());
        self::assertSame(404, $handler->handle($this->request('POST', '/job/late'))->getStatusCode());
    }
}
