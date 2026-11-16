<?php

declare(strict_types=1);

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Symfony\Routing\DaprRouteLoader;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Sends requests through a Symfony `HttpKernel` with the `dapr` route loader's routes next to application routes
 * that would shadow some of them, down to handler services of a kernel booted with `DaprBundle`.
 */
// @mago-expect lint:too-many-methods — one test per sidecar callback that crosses the bridge
class SymfonyBridgeTest extends TestCase
{
    private const array DAPR = [
        'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo']],
        'actors_config' => ['reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]],
        'subscriptions' => [
            ['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => 'app.topic_handler'],
            ['pubsub_name' => 'bus', 'topic' => 'declared', 'route' => '/app/declared'],
        ],
        'bindings' => [
            ['name' => 'cron', 'handler' => 'app.binding_handler'],
            ['name' => 'hooks', 'handler' => 'app.binding_handler', 'route' => '/hooks/{id}'],
        ],
        'jobs' => [['name' => 'nightly', 'handler' => 'app.job_handler'], ['name' => '*', 'handler' => 'app.any_job_handler']],
    ];

    /** @var list<SymfonyBridgeKernel> */
    private array $kernels = [];

    /** The default kernel is compiled once for the class; each test only clears what its handlers recorded. */
    private static ?SymfonyBridgeKernel $sharedKernel = null;

    private static ?HttpKernel $sharedHttp = null;

    private ContainerInterface $container;

    private HttpKernel $http;

    #[\Override]
    protected function setUp(): void
    {
        if (self::$sharedHttp === null) {
            self::$sharedHttp = $this->boot(self::DAPR);
            self::$sharedKernel = array_pop($this->kernels);
        }
        $this->http = self::$sharedHttp;
        $this->container = self::$sharedKernel->getContainer();
        foreach (['topic', 'binding', 'job', 'any_job'] as $alias) {
            $this->container->get("test.{$alias}")->received = [];
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$sharedKernel?->cleanUp();
        self::$sharedKernel = self::$sharedHttp = null;
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(static fn(SymfonyBridgeKernel $kernel) => $kernel->cleanUp(), $this->kernels);
    }

    public function testRouteLoaderYieldsOneRoutePerHandlerRouteWithTheSameMethodsAndPaths(): void
    {
        $expected = array_map(
            static fn($route): array => [$route->methods, $route->path],
            $this->container->get('test.handler')->routes(),
        );
        $loaded = array_map(
            static fn(Route $route): array => [$route->getMethods(), $route->getPath()],
            array_values($this->container->get('test.loader')->load('.', 'dapr')->all()),
        );

        self::assertNotEmpty($expected);
        self::assertSame($expected, $loaded);
        self::assertContains([['GET'], '/dapr/config'], $loaded);
        self::assertContains([['POST'], '/dapr/pubsub/bus/orders'], $loaded);
        self::assertContains([['POST'], '/cron'], $loaded);
        self::assertContains([['POST'], '/job/{name}'], $loaded);
        self::assertNotContains([['POST'], '/app/declared'], $loaded, 'a declaration-only subscription is no handler route');
    }

    public function testLoaderOnlyServesTheDaprResourceType(): void
    {
        $loader = $this->container->get('test.loader');

        self::assertTrue($loader->supports('.', 'dapr'));
        self::assertFalse($loader->supports('.', 'attribute'));
    }

    public function testConfigIsServedThroughTheController(): void
    {
        $response = $this->send('GET', '/dapr/config');

        self::assertSame(200, $response->getStatusCode());
        $config = json_decode((string) $response->getContent(), true);
        self::assertSame(['Foo'], $config['entities']);
        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config['reentrancy']);
    }

    public function testHealthIsNotShadowedByAnApplicationCatchAllRoute(): void
    {
        self::assertNotSame('app page', $this->send('GET', '/healthz')->getContent());
        self::assertSame('app page', $this->send('GET', '/anything')->getContent());
    }

    public function testDiscoveryListsTheConfiguredSubscriptions(): void
    {
        $topics = json_decode((string) $this->send('GET', '/dapr/subscribe')->getContent(), true);

        self::assertSame(
            [
                ['pubsubname' => 'bus', 'topic' => 'orders', 'route' => '/dapr/pubsub/bus/orders'],
                ['pubsubname' => 'bus', 'topic' => 'declared', 'route' => '/app/declared'],
            ],
            $topics,
        );
    }

    public function testTopicDeliveryReachesTheHandlerService(): void
    {
        $response = $this->send('POST', '/dapr/pubsub/bus/orders', self::CLOUD_EVENT, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        $received = $this->container->get('test.topic')->received;
        self::assertCount(1, $received);
        self::assertSame('orders', $received[0]->topic);
    }

    public function testBindingProbeAndEventReachTheHandlerService(): void
    {
        self::assertSame(200, $this->send('OPTIONS', '/cron')->getStatusCode());

        $this->send('POST', '/cron', '{"tick":1}', 'application/json');

        $received = $this->container->get('test.binding')->received;
        self::assertCount(1, $received);
        self::assertSame('{"tick":1}', $received[0]->body);
    }

    public function testNamedAndCatchAllJobsReachTheirOwnHandlerServices(): void
    {
        $this->send('POST', '/job/nightly', '{"data":"n"}', 'application/json');
        $this->send('POST', '/job/other', '{"data":"o"}', 'application/json');

        self::assertSame(['nightly'], array_map(static fn($e) => $e->name, $this->container->get('test.job')->received));
        self::assertSame(['other'], array_map(static fn($e) => $e->name, $this->container->get('test.any_job')->received));
    }

    public function testHandlerServicesStayPrivate(): void
    {
        self::assertFalse($this->container->has('app.topic_handler'));
        self::assertFalse($this->container->has('app.job_handler'));
    }

    /**
     * Symfony decodes the path before it matches, so `x%2Fy` looks like two segments. The core still has to receive
     * the request and decode the id itself.
     */
    public function testAnActorIdWithAnEncodedSlashReachesTheCore(): void
    {
        $response = $this->send('PUT', '/actors/Foo/x%2Fy/method/run', '{}', 'application/json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('"x\/y"', $response->getContent(), 'the actor was activated with the decoded id');
    }

    public function testTimerReminderAndDeactivateReachTheCoreForAnIdWithAnEncodedSlash(): void
    {
        $timer = $this->send('PUT', '/actors/Foo/x%2Fy/method/timer/t1', '{"callback":"run"}', 'application/json');
        $reminder = $this->send(
            'PUT',
            '/actors/Foo/x%2Fy/method/remind/r1',
            '{"dueTime":"0h0m5s0us","period":"0h0m5s0us","data":null}',
            'application/json',
        );
        $deactivate = $this->send('DELETE', '/actors/Foo/x%2Fy');

        self::assertSame([200, 200, 200], [$timer->getStatusCode(), $reminder->getStatusCode(), $deactivate->getStatusCode()]);
        self::assertSame('"x\/y"', $timer->getContent(), 'the timer ran its callback on the decoded id');
    }

    public function testAJobNameWithAnEncodedSlashReachesTheCatchAllHandler(): void
    {
        $this->send('POST', '/job/a%2Fb', '{"data":"x"}', 'application/json');

        self::assertSame([], $this->container->get('test.job')->received);
        self::assertSame(['a/b'], array_map(static fn($e) => $e->name, $this->container->get('test.any_job')->received));
    }

    /**
     * Registration rejects job names with a slash, so the real cases are requests for names that no handler owns.
     * Their 404 has to be the core's JSON, which the sidecar reads, and not Symfony's page.
     */
    public function testAnUnregisteredJobNameWithAnEncodedSlashGetsTheCoreNotFound(): void
    {
        $this->http = $this->boot(['jobs' => [['name' => 'nightly', 'handler' => 'app.job_handler']]] + self::DAPR_WITHOUT_JOBS);

        $encoded = $this->send('POST', '/job/a%2Fb', '{}', 'application/json');
        $split = $this->send('POST', '/job/a/b', '{}', 'application/json');

        self::assertSame(404, $encoded->getStatusCode());
        self::assertStringContainsString('ERR_JOB_HANDLER_NOT_FOUND', (string) $encoded->getContent());
        self::assertSame(404, $split->getStatusCode());
        self::assertStringContainsString('ERR_NOT_FOUND', (string) $split->getContent());
    }

    /**
     * The relaxed placeholders only belong to the two prefixes the core reserves. An application route elsewhere, or
     * under a prefix with another method, keeps working.
     */
    public function testRelaxedPlaceholdersDoNotShadowApplicationRoutes(): void
    {
        self::assertSame('app ui', $this->send('GET', '/actors-ui/1/2')->getContent());
        self::assertSame('app jobs', $this->send('GET', '/jobs/nightly/1')->getContent());
        self::assertSame('app job board', $this->send('POST', '/job-board/a/b')->getContent());
        self::assertSame('app actors', $this->send('GET', '/actors/Foo/x/y')->getContent());
        // A templated route of the application's own keeps Symfony's default placeholder, so it cannot swallow `1/items`.
        self::assertSame('app hook items', $this->send('POST', '/hooks/1/items')->getContent());
    }

    /**
     * The default route of a subscription holds the `rawurlencode`d names, but Symfony matches the decoded path.
     */
    public function testTopicDeliveryWithASpaceAndAColonInTheNamesReachesTheHandlerService(): void
    {
        $this->http = $this->boot([
            'subscriptions' => [
                ['pubsub_name' => 'my bus', 'topic' => 'orders:eu', 'handler' => 'app.topic_handler'],
            ],
        ]);

        $response = $this->send(
            'POST',
            '/dapr/pubsub/my%20bus/orders%3Aeu',
            self::CLOUD_EVENT,
            'application/cloudevents+json',
        );

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        $received = $this->container->get('test.topic')->received;
        self::assertCount(1, $received);
        self::assertSame(['my bus', 'orders:eu'], [$received[0]->pubsubName, $received[0]->topic]);
    }

    public function testACustomBindingRouteWithAnEncodedCharacterReachesTheHandlerService(): void
    {
        $this->http = $this->boot([
            'bindings' => [['name' => 'ledger', 'handler' => 'app.binding_handler', 'route' => '/ledger%3Aentries']],
        ]);

        self::assertSame(200, $this->send('OPTIONS', '/ledger%3Aentries')->getStatusCode());
        $this->send('POST', '/ledger%3Aentries', '{"tick":1}', 'application/json');

        $received = $this->container->get('test.binding')->received;
        self::assertCount(1, $received);
        self::assertSame('{"tick":1}', $received[0]->body);
    }

    /**
     * Names whose decoded form Symfony would read as route syntax or normalise away: braces become a placeholder, a
     * trailing space is trimmed from the path, a trailing `$` is stripped from a requirement, and a slash adds a
     * segment.
     *
     * @return iterable<string, array{string}>
     */
    public static function topicNames(): iterable
    {
        yield 'braces' => ['a{b}'];
        yield 'one brace' => ['a{b'];
        yield 'trailing space' => ['orders '];
        yield 'trailing dollar' => ['cost$'];
        yield 'leading caret' => ['^cost'];
        yield 'slash' => ['eu/orders'];
        yield 'dot' => ['orders.v1'];
        yield 'percent' => ['100%'];
        yield 'plus' => ['a+b'];
        yield 'question mark' => ['why?'];
        yield 'non-ascii' => ['bestellungen-ü'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('topicNames')]
    public function testTopicDeliveryWorksForNamesThatNeedCareInASymfonyPath(string $topic): void
    {
        $this->http = $this->boot([
            'subscriptions' => [['pubsub_name' => 'bus', 'topic' => $topic, 'handler' => 'app.topic_handler']],
        ]);

        $response = $this->send(
            'POST',
            '/dapr/pubsub/bus/' . rawurlencode($topic),
            self::CLOUD_EVENT,
            'application/cloudevents+json',
        );

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame([$topic], array_map(static fn($e) => $e->topic, $this->container->get('test.topic')->received));
    }

    /**
     * Symfony cannot tell `a%2Fb` from `a/b`, so the route of a name with a slash also takes the split path. The
     * controller then hands the request to the core, which matches the encoded path and answers its own 404.
     */
    public function testASplitPathNextToATopicWithAnEncodedSlashGetsTheCoreNotFound(): void
    {
        $this->http = $this->boot([
            'subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'eu/orders', 'handler' => 'app.topic_handler']],
        ]);

        $split = $this->send('POST', '/dapr/pubsub/bus/eu/orders', self::CLOUD_EVENT, 'application/cloudevents+json');

        self::assertSame(404, $split->getStatusCode());
        self::assertStringContainsString('ERR_NOT_FOUND', (string) $split->getContent());
        self::assertSame([], $this->container->get('test.topic')->received);
    }

    /**
     * A decoded literal stays literal: the route of a topic named `a{b}` must not read the braces as a placeholder
     * and take the path of another topic.
     */
    public function testALiteralWithBracesDoesNotMatchOtherPaths(): void
    {
        $this->http = $this->boot([
            'subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'a{b}', 'handler' => 'app.topic_handler']],
        ]);

        try {
            $this->send('POST', '/dapr/pubsub/bus/axb', self::CLOUD_EVENT, 'application/cloudevents+json');
            self::fail('Symfony should not have found a route for the other topic');
        } catch (NotFoundHttpException) {
            self::assertSame([], $this->container->get('test.topic')->received);
        }
    }

    /**
     * Whatever Symfony matches, the core matches the original request again, so every shape must answer exactly as it
     * does when the handler is called directly.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function requests(): iterable
    {
        yield 'config' => ['GET', '/dapr/config', ''];
        yield 'subscribe' => ['GET', '/dapr/subscribe', ''];
        yield 'method' => ['PUT', '/actors/Foo/plain/method/run', '{}'];
        yield 'method, encoded id' => ['PUT', '/actors/Foo/x%2Fy/method/run', '{}'];
        yield 'method, encoded colon' => ['PUT', '/actors/Foo/a%3Ab/method/run', '{}'];
        yield 'method, extra segments' => ['PUT', '/actors/Foo/a/b/c/method/run', '{}'];
        yield 'method, unknown type' => ['PUT', '/actors/Nope/x%2Fy/method/run', '{}'];
        yield 'timer' => ['PUT', '/actors/Foo/x%2Fy/method/timer/t1', '{"callback":"run"}'];
        yield 'reminder' => ['PUT', '/actors/Foo/x%2Fy/method/remind/r1', '{"dueTime":"0h0m5s0us","period":"0h0m5s0us","data":null}'];
        yield 'deactivate' => ['DELETE', '/actors/Foo/x%2Fy', ''];
        yield 'named job' => ['POST', '/job/nightly', '{}'];
        yield 'catch-all job' => ['POST', '/job/other', '{}'];
        yield 'job, encoded slash' => ['POST', '/job/a%2Fb', '{}'];
        yield 'job, split name' => ['POST', '/job/a/b', '{}'];
        yield 'topic' => ['POST', '/dapr/pubsub/bus/orders', self::CLOUD_EVENT];
        yield 'binding event' => ['POST', '/cron', '{"tick":1}'];
        yield 'binding probe' => ['OPTIONS', '/cron', ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requests')]
    public function testEveryDaprRouteAnswersAsTheCoreDoesWhenCalledDirectly(string $method, string $uri, string $body): void
    {
        $direct = $this->container->get('test.handler')->handle(new ServerRequest(
            $method,
            'http://localhost' . $uri,
            ['Content-Type' => str_contains($body, 'specversion') ? 'application/cloudevents+json' : 'application/json'],
            $body,
        ));

        $routed = $this->send(
            $method,
            $uri,
            $body,
            str_contains($body, 'specversion') ? 'application/cloudevents+json' : 'application/json',
        );

        self::assertSame($direct->getStatusCode(), $routed->getStatusCode());
        self::assertSame((string) $direct->getBody(), (string) $routed->getContent());
    }

    private const string CLOUD_EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"order.created","datacontenttype":"application/json","data":{"sku":"a-1"}}';

    private const array DAPR_WITHOUT_JOBS = [
        'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo']],
    ];

    /**
     * @param array<string, mixed> $dapr
     */
    private function boot(array $dapr): HttpKernel
    {
        $kernel = new SymfonyBridgeKernel($dapr, static function (ContainerBuilder $container): void {
            foreach ([
                'handler' => DaprAppHandler::class,
                'loader' => DaprRouteLoader::class,
                'topic' => 'app.topic_handler',
                'binding' => 'app.binding_handler',
                'job' => 'app.job_handler',
                'any_job' => 'app.any_job_handler',
            ] as $alias => $id) {
                $container->setAlias("test.{$alias}", $id)->setPublic(true);
            }
        });
        $this->kernels[] = $kernel;
        $kernel->boot();
        $this->container = $kernel->getContainer();

        // The application's routes come first, as `/{page}` in an app would. Symfony takes the first match.
        $app = static fn(string $content): Closure => static fn(): Response => new Response($content);
        $routes = new RouteCollection();
        $routes->add('app_page', new Route('/{page}', ['_controller' => $app('app page')]));
        $routes->add('app_ui', new Route('/actors-ui/{a}/{b}', ['_controller' => $app('app ui')]));
        $routes->add('app_jobs', new Route('/jobs/{x}/{y}', ['_controller' => $app('app jobs')]));
        $routes->add('app_job_board', new Route('/job-board/{a}/{b}', ['_controller' => $app('app job board')]));
        $routes->add('app_actors', new Route('/actors/{a}/{b}/{c}', ['_controller' => $app('app actors')], methods: ['GET']));
        $routes->add('app_hook_items', new Route('/hooks/{id}/items', ['_controller' => $app('app hook items')]));
        $routes->addCollection($this->container->get('test.loader')->load('.', 'dapr'));

        $stack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener(new UrlMatcher($routes, new RequestContext()), $stack));

        return new HttpKernel($dispatcher, new ContainerControllerResolver($this->container), $stack, new ArgumentResolver());
    }

    private function send(string $method, string $uri, string $body = '', string $contentType = ''): Response
    {
        $request = Request::create($uri, $method, content: $body);
        if ($contentType !== '') {
            $request->headers->set('Content-Type', $contentType);
        }

        return $this->http->handle($request);
    }
}
