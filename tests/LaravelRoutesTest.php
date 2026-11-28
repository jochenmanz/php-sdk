<?php

declare(strict_types=1);

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\Controller\DaprCallbackController;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Fixtures\Laravel\Application;
use Fixtures\Laravel\AppPageController;
use Fixtures\Laravel\Counter;
use Fixtures\Laravel\MarkResponse;
use Fixtures\Laravel\RecordingAnyJobHandler;
use Fixtures\Laravel\RecordingBindingHandler;
use Fixtures\Laravel\RecordingJobHandler;
use Fixtures\Laravel\RecordingTopicHandler;
use Fixtures\Laravel\RejectUnsafeMethods;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;

/**
 * The provider's routes on a real Illuminate `Router`: what it registers, outside which middleware, and that requests
 * dispatched through it, cached or not, reach the `DaprAppHandler` and come back intact.
 */
class LaravelRoutesTest extends TestCase
{
    private const string EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

    /** @var list<string> */
    private array $files = [];

    #[\Override]
    protected function setUp(): void
    {
        RecordingTopicHandler::$instances = 0;
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testOneRoutePerCallbackRouteTargetsTheControllerClass(): void
    {
        $app = $this->boot();

        $expected = $app->make(DaprAppHandler::class)->routes();
        $routes = $app->router()->getRoutes()->getRoutes();

        self::assertGreaterThan(8, count($expected));
        self::assertCount(count($expected), $routes);
        foreach ($routes as $index => $route) {
            // Laravel matches the percent-decoded path, so the registered URI is the template with its literals decoded.
            self::assertSame(rawurldecode($expected[$index]->path), '/' . $route->uri());
            self::assertEqualsCanonicalizing(
                [...$expected[$index]->methods, ...($expected[$index]->methods === ['GET'] ? ['HEAD'] : [])],
                $route->methods(),
            );
            self::assertSame(DaprCallbackController::class, $route->getControllerClass());
            self::assertIsString($route->getAction('uses'));
        }
    }

    public function testRoutesAreOutsideTheWebGroupAndTakeTheConfiguredMiddleware(): void
    {
        $app = $this->boot(['middleware' => ['dapr.mark']], static function (Router $router): void {
            $router->aliasMiddleware('dapr.mark', MarkResponse::class);
        });

        foreach ($app->router()->getRoutes()->getRoutes() as $route) {
            self::assertSame(['dapr.mark'], $route->middleware());
        }
        self::assertSame('yes', $app->send('GET', '/healthz')->headers->get('X-Marked'));
    }

    public function testASidecarPostIsNotRefusedLikeAWebGroupPost(): void
    {
        $app = $this->boot(registerApp: static function (Router $router): void {
            $router->middlewareGroup('web', [RejectUnsafeMethods::class]);
            $router->middleware('web')->post('/app/form', static fn(): string => 'saved');
        });

        self::assertSame(419, $app->send('POST', '/app/form')->getStatusCode());
        self::assertSame(200, $app->send('POST', '/job/nightly', '{"data":"n"}', 'application/json')->getStatusCode());
        self::assertSame(200, $app->send('POST', '/cron', '{"tick":1}', 'application/json')->getStatusCode());
        self::assertSame(
            '{"status":"SUCCESS"}',
            $app->send('POST', '/dapr/pubsub/bus/orders', self::EVENT, 'application/cloudevents+json')->getContent(),
        );
    }

    public function testDisablingTheFlagRegistersNoRoutes(): void
    {
        $app = $this->boot(['enabled' => false]);

        self::assertCount(0, $app->router()->getRoutes());
    }

    public function testRoutesAreOnByDefaultWithoutTheRoutesBlock(): void
    {
        $app = $this->boot();

        self::assertGreaterThan(0, count($app->router()->getRoutes()));
    }

    public function testRoutesAreNotRegisteredWhenTheApplicationCachedThem(): void
    {
        $app = $this->boot(cached: true);

        self::assertCount(0, $app->router()->getRoutes());
    }

    public function testConfigIsServedAndKeepsTheActorTypeAndDurations(): void
    {
        $response = $this->boot()->send('GET', '/dapr/config');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        $config = json_decode((string) $response->getContent(), true);
        self::assertSame(['Foo'], $config['entities']);
        self::assertSame('1h0m0s0us', $config['actorIdleTimeout']);
        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config['reentrancy']);
    }

    public function testDiscoveryListsTheConfiguredSubscriptions(): void
    {
        $response = $this->boot()->send('GET', '/dapr/subscribe');

        self::assertSame(
            [
                [
                    'pubsubname' => 'bus',
                    'topic' => 'orders',
                    'route' => '/dapr/pubsub/bus/orders',
                    'deadLetterTopic' => 'orders-dead',
                ],
                [
                    'pubsubname' => 'bus',
                    'topic' => 'batch',
                    'route' => '/dapr/pubsub/bus/batch',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 10],
                ],
                ['pubsubname' => 'my bus', 'topic' => 'orders:eu', 'route' => '/dapr/pubsub/my%20bus/orders%3Aeu'],
            ],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testTopicDeliveryReachesTheContainerBuiltHandlerLazily(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingTopicHandler::class);

        self::assertSame(0, RecordingTopicHandler::$instances, 'The handler is built when the first event arrives');
        $response = $app->send('POST', '/dapr/pubsub/bus/orders', self::EVENT, 'application/cloudevents+json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame(1, RecordingTopicHandler::$instances);
        self::assertSame(['sku' => 'a-1'], (array) $app->make(RecordingTopicHandler::class)->received[0]->event->data);
    }

    public function testABulkDeliveryReachesTheHandlerEntryByEntry(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingTopicHandler::class);
        $envelope = json_encode([
            'id' => 'bulk-1',
            'topic' => 'batch',
            'pubsubname' => 'bus',
            'entries' => [
                ['entryId' => 'e1', 'event' => json_decode(self::EVENT, true)],
                ['entryId' => 'e2', 'event' => json_decode(self::EVENT, true)],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $app->send('POST', '/dapr/pubsub/bus/batch', $envelope, 'application/json');

        self::assertSame(
            ['statuses' => [['entryId' => 'e1', 'status' => 'SUCCESS'], ['entryId' => 'e2', 'status' => 'SUCCESS']]],
            json_decode((string) $response->getContent(), true),
        );
        self::assertCount(2, $app->make(RecordingTopicHandler::class)->received);
    }

    public function testADefaultRouteWithEncodedNamesIsMatchedDecoded(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingTopicHandler::class);

        $response = $app->send(
            'POST',
            '/dapr/pubsub/my%20bus/orders%3Aeu',
            self::EVENT,
            'application/cloudevents+json',
        );

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame('my bus', $app->make(RecordingTopicHandler::class)->received[0]->pubsubName);
    }

    public function testEncodedLiteralBracesAndSlashesReachTheSubscription(): void
    {
        $app = $this->boot(subscriptions: [
            ['pubsub_name' => 'bus/main', 'topic' => '{orders}$', 'handler' => RecordingTopicHandler::class],
            ['pubsub_name' => 'bus/other', 'topic' => '{payments}', 'handler' => RecordingTopicHandler::class],
        ]);
        $app->singleton(RecordingTopicHandler::class);

        $response = $app->send('POST', '/dapr/pubsub/bus%2Fmain/%7Borders%7D%24', self::EVENT, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        $other = $app->send('POST', '/dapr/pubsub/bus%2Fother/%7Bpayments%7D', self::EVENT, 'application/cloudevents+json');
        self::assertSame('{"status":"SUCCESS"}', $other->getContent());
        self::assertCount(2, $app->make(RecordingTopicHandler::class)->received);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $app->send('POST', '/dapr/pubsub/bus%2Fmain/different', self::EVENT);
    }

    public function testAHandlerCanBeAContainerBindingNameInsteadOfAClass(): void
    {
        $app = $this->boot(subscriptions: [
            ['pubsub_name' => 'bus', 'topic' => 'named', 'handler' => 'app.named-handler'],
        ]);
        $app->singleton('app.named-handler', RecordingTopicHandler::class);

        $response = $app->send('POST', '/dapr/pubsub/bus/named', self::EVENT, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertCount(1, $app->make('app.named-handler')->received);
    }

    public function testBindingProbeAndEventReachTheirHandler(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingBindingHandler::class);

        self::assertSame(200, $app->send('OPTIONS', '/cron')->getStatusCode());
        $response = $app->send('POST', '/cron', '{"tick":1}', 'application/json');

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $app->make(RecordingBindingHandler::class)->received);
    }

    public function testNamedAndCatchAllJobsReachTheirHandlers(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingJobHandler::class);
        $app->singleton(RecordingAnyJobHandler::class);

        $app->send('POST', '/job/nightly', '{"data":"n"}', 'application/json');
        $app->send('POST', '/job/x', '{"data":"x"}', 'application/json');

        self::assertSame(['nightly'], $this->jobNames($app->make(RecordingJobHandler::class)));
        self::assertSame(['x'], $this->jobNames($app->make(RecordingAnyJobHandler::class)));
    }

    public function testEncodedSlashesInAnActorIdAndAJobNameReachTheHandler(): void
    {
        $app = $this->boot();
        $app->singleton(RecordingAnyJobHandler::class);

        $actor = $app->send('PUT', '/actors/Foo/x%2Fy/method/run', '{}', 'application/json');
        $app->send('POST', '/job/a%2Fb', '{"data":"n"}', 'application/json');

        self::assertSame(200, $actor->getStatusCode());
        self::assertSame('"x\/y"', $actor->getContent());
        self::assertSame(['a/b'], $this->jobNames($app->make(RecordingAnyJobHandler::class)));
    }

    public function testTheHandlersOwnAnswersComeBackIntact(): void
    {
        $app = $this->boot();

        $unknown = $app->send('PUT', '/actors/Nope/1/method/run', '{}', 'application/json');

        self::assertSame(404, $unknown->getStatusCode());
        self::assertSame('ERR_ACTOR_NOT_FOUND', json_decode((string) $unknown->getContent(), true)['errorCode']);
        self::assertSame(200, $app->send('GET', '/healthz')->getStatusCode());
        self::assertSame('', $app->send('GET', '/healthz')->getContent());
    }

    public function testAWrongMethodOnADaprPathIsRefusedByTheRouterBeforeTheHandler(): void
    {
        $app = $this->boot();

        $this->expectException(Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class);

        $app->send('POST', '/dapr/config');
    }

    public function testDaprRoutesWinOverAnApplicationCatchAllRegisteredAfterThem(): void
    {
        $app = $this->boot(registerApp: static function (Router $router): void {
            $router->get('/{page}', static fn(string $page): string => "app page {$page}");
        });

        self::assertSame('', $app->send('GET', '/healthz')->getContent());
        self::assertSame('app page about', $app->send('GET', '/about')->getContent());
    }

    public function testCachedRoutesDispatchLikeTheRegisteredOnes(): void
    {
        $cached = $this->roundTripThroughRouteCache($this->boot());
        $cached->singleton(RecordingAnyJobHandler::class);

        self::assertSame(200, $cached->send('GET', '/dapr/config')->getStatusCode());
        self::assertSame(
            '"x\/y"',
            $cached->send('PUT', '/actors/Foo/x%2Fy/method/run', '{}', 'application/json')->getContent(),
        );
        $cached->send('POST', '/job/a%2Fb', '{"data":"n"}', 'application/json');
        self::assertSame(['a/b'], $this->jobNames($cached->make(RecordingAnyJobHandler::class)));
        self::assertSame(
            '{"status":"SUCCESS"}',
            $cached
                ->send('POST', '/dapr/pubsub/my%20bus/orders%3Aeu', self::EVENT, 'application/cloudevents+json')
                ->getContent(),
        );
        self::assertSame(200, $cached->send('OPTIONS', '/cron')->getStatusCode());
    }

    public function testCachedDaprRoutesStillWinOverAnApplicationCatchAll(): void
    {
        $cached = $this->roundTripThroughRouteCache($this->boot(registerApp: static function (Router $router): void {
            $router->get('/{page}', AppPageController::class);
        }));

        self::assertSame(200, $cached->send('GET', '/healthz')->getStatusCode());
        self::assertSame('', $cached->send('GET', '/healthz')->getContent());
        self::assertSame('app page about', $cached->send('GET', '/about')->getContent());
    }

    /**
     * Compiles the registered routes the way `artisan route:cache` does and loads them into a new application. Fails
     * when an action cannot be serialized, which a closure would.
     */
    private function roundTripThroughRouteCache(Application $registered): Application
    {
        $file = tempnam(sys_get_temp_dir(), 'dapr-routes-');
        $this->files[] = $file;
        file_put_contents(
            $file,
            '<?php return ' . var_export($registered->router()->getRoutes()->compile(), true) . ';',
        );

        $fresh = $this->boot(cached: true);
        $fresh->router()->setCompiledRoutes(require $file);

        return $fresh;
    }

    /**
     * @param array<string, mixed> $routes the `routes` block of `config/dapr.php`
     * @param null|Closure(Router): void $beforeBoot registers application services, such as a middleware alias
     * @param null|Closure(Router): void $registerApp registers application routes after the provider booted
     * @param list<array<string, mixed>> $subscriptions further `subscriptions` entries
     */
    private function boot(
        array $routes = [],
        ?Closure $beforeBoot = null,
        ?Closure $registerApp = null,
        bool $cached = false,
        array $subscriptions = [],
    ): Application {
        $app = new Application([
            'dapr' => [
                'actors' => [['class' => Counter::class, 'type' => 'Foo']],
                'actors_config' => [
                    'idle_timeout' => 3600,
                    'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
                ],
                'subscriptions' => [
                    [
                        'pubsub_name' => 'bus',
                        'topic' => 'orders',
                        'handler' => RecordingTopicHandler::class,
                        'dead_letter_topic' => 'orders-dead',
                    ],
                    [
                        'pubsub_name' => 'bus',
                        'topic' => 'batch',
                        'handler' => RecordingTopicHandler::class,
                        'bulk' => ['max_messages_count' => 10],
                    ],
                    ['pubsub_name' => 'my bus', 'topic' => 'orders:eu', 'handler' => RecordingTopicHandler::class],
                    ...$subscriptions,
                ],
                'bindings' => [['name' => 'cron', 'handler' => RecordingBindingHandler::class]],
                'jobs' => [
                    ['name' => 'nightly', 'handler' => RecordingJobHandler::class],
                    ['name' => '*', 'handler' => RecordingAnyJobHandler::class],
                ],
                'routes' => $routes,
            ],
        ]);
        $app->routesCached = $cached;
        $beforeBoot?->__invoke($app->router());

        $provider = new DaprServiceProvider($app);
        $provider->register();
        $provider->boot();
        $registerApp?->__invoke($app->router());

        return $app;
    }

    /**
     * @return list<string>
     */
    private function jobNames(object $handler): array
    {
        return array_map(static fn($job): string => $job->name, $handler->received);
    }
}
