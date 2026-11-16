<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The production wiring: FrameworkBundle loads `DaprBundle`, the application imports the Dapr routes with
 * `$routes->import('.', 'dapr')`, and requests go through `Kernel::handle()` with the compiled router, the
 * `routing.loader` tag and `controller.service_arguments` resolving the bridge controller.
 */
// @mago-expect lint:too-many-methods — one test per wiring concern of the compiled router
class SymfonyFrameworkBundleTest extends TestCase
{
    /** Compiled once for the class: each test only clears what the handlers recorded. */
    private static ?SymfonyFrameworkKernel $sharedKernel = null;

    private SymfonyFrameworkKernel $kernel;

    #[\Override]
    protected function setUp(): void
    {
        self::$sharedKernel ??= self::bootKernel();
        $this->kernel = self::$sharedKernel;
        foreach (['app.topic_handler', 'app.binding_handler', 'app.job_handler', 'app.any_job_handler'] as $id) {
            $this->service($id)->received = [];
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$sharedKernel?->cleanUp();
        self::$sharedKernel = null;
    }

    private static function bootKernel(): SymfonyFrameworkKernel
    {
        $kernel = new SymfonyFrameworkKernel([
            'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo']],
            'actors_config' => ['idle_timeout' => 3600, 'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]],
            'subscriptions' => [
                ['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'my bus', 'topic' => 'orders:eu', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'a{b}', 'handler' => 'app.topic_handler'],
                // `%%` is the container's escape for a literal `%`: this topic is `%name%`.
                ['pubsub_name' => 'bus', 'topic' => '%%name%%', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'ü', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => '注文', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => '{cost}$', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'a.b', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'x.y{', 'handler' => 'app.topic_handler'],
            ],
            'bindings' => [
                ['name' => 'cron', 'handler' => 'app.binding_handler'],
                ['name' => 'ledger', 'handler' => 'app.binding_handler', 'route' => '/ledger%3Aentries'],
                // The segment at index 2 is a literal that needs a generated placeholder, named like this one. The
                // container reads `%7Bx%` as a parameter, so the route's own `%` are doubled: it is `/hooks/%7Bx%7D/…`.
                ['name' => 'clash', 'handler' => 'app.binding_handler', 'route' => '/hooks/%%7Bx%%7D/{_dapr_literal_2}'],
                // `%FF` decodes to a byte that is not UTF-8, which the loader can only match bytewise.
                ['name' => 'raw-byte', 'handler' => 'app.binding_handler', 'route' => '/raw/%FF'],
            ],
            'jobs' => [['name' => 'nightly', 'handler' => 'app.job_handler'], ['name' => '*', 'handler' => 'app.any_job_handler']],
        ]);
        $kernel->boot();

        return $kernel;
    }

    public function testActorConfigIsServedThroughTheImportedRoutes(): void
    {
        $response = $this->send('GET', '/dapr/config');

        self::assertSame(200, $response->getStatusCode());
        $config = json_decode((string) $response->getContent(), true);
        self::assertSame(['Foo'], $config['entities']);
        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config['reentrancy']);
        self::assertSame('1h0m0s0us', $config['actorIdleTimeout']);
    }

    public function testTopicDeliveryReachesTheHandlerService(): void
    {
        $event = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

        $response = $this->send('POST', '/dapr/pubsub/bus/orders', $event, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertCount(1, $this->service('app.topic_handler')->received);
    }

    public function testTopicDeliveryWithASpaceAndAColonInTheNamesReachesTheHandlerServiceThroughTheCompiledRouter(): void
    {
        $event = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

        $response = $this->send('POST', '/dapr/pubsub/my%20bus/orders%3Aeu', $event, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        $received = $this->service('app.topic_handler')->received;
        self::assertCount(1, $received);
        self::assertSame(['my bus', 'orders:eu'], [$received[0]->pubsubName, $received[0]->topic]);
    }

    public function testATopicWithBracesIsDeliveredAndDoesNotTakeOtherTopics(): void
    {
        $event = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

        $other = $this->send('POST', '/dapr/pubsub/bus/axb', $event, 'application/cloudevents+json');
        $own = $this->send('POST', '/dapr/pubsub/bus/a%7Bb%7D', $event, 'application/cloudevents+json');

        self::assertSame(404, $other->getStatusCode());
        self::assertSame('{"status":"SUCCESS"}', $own->getContent());
        self::assertSame(['a{b}'], array_map(static fn($e) => $e->topic, $this->service('app.topic_handler')->received));
    }

    /**
     * The riskiest escapes of a literal that cannot stand in the path: a `%name%` pair the router would resolve as a
     * parameter, a high byte, and a trailing `$` that Symfony would strip as an anchor.
     *
     * @return iterable<string, array{string}>
     */
    public static function escapedTopics(): iterable
    {
        yield 'percent pair' => ['%name%'];
        yield 'high byte' => ['ü'];
        yield 'code point beyond Latin-1' => ['注文'];
        yield 'braces and trailing dollar' => ['{cost}$'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('escapedTopics')]
    public function testTopicsWithEscapedLiteralsAreDeliveredThroughTheCompiledRouter(string $topic): void
    {
        $event = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

        $response = $this->send('POST', '/dapr/pubsub/bus/' . rawurlencode($topic), $event, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame([$topic], array_map(static fn($e) => $e->topic, $this->service('app.topic_handler')->received));
    }

    /**
     * Regex-sensitive characters stay literal, both inline (`a.b`) and in a requirement (`x.y{`).
     */
    public function testRegexSensitiveTopicsDoNotMatchLookalikePaths(): void
    {
        $event = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

        $inline = $this->send('POST', '/dapr/pubsub/bus/axb', $event, 'application/cloudevents+json');
        $escaped = $this->send('POST', '/dapr/pubsub/bus/xzy%7B', $event, 'application/cloudevents+json');

        self::assertSame([404, 404], [$inline->getStatusCode(), $escaped->getStatusCode()]);
        self::assertSame([], $this->service('app.topic_handler')->received);
    }

    /**
     * A generated placeholder name must not repeat the route's own: Symfony would refuse to compile the router, and
     * every request would fail with it.
     */
    public function testAGeneratedPlaceholderNameDoesNotClashWithTheRoutesOwn(): void
    {
        $response = $this->send('POST', '/hooks/%7Bx%7D/42', '{"tick":1}', 'application/json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"tick":1}', $this->service('app.binding_handler')->received[0]->body);
        self::assertSame(200, $this->send('GET', '/dapr/config')->getStatusCode());
    }

    /**
     * The router forces `utf8` on its routes unless a route states otherwise. A literal that is not valid UTF-8 can
     * only be matched bytewise, and a route that cannot compile or match would take the other routes down with it.
     */
    public function testABindingRouteWithAnInvalidUtf8ByteIsDeliveredAndTheOtherRoutesStillAnswer(): void
    {
        $response = $this->send('POST', '/raw/%FF', '{"tick":1}', 'application/json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"tick":1}', $this->service('app.binding_handler')->received[0]->body);
        self::assertSame(200, $this->send('GET', '/dapr/config')->getStatusCode());
    }

    public function testACustomBindingRouteWithAnEncodedCharacterReachesItsHandlerThroughTheCompiledRouter(): void
    {
        $this->send('POST', '/ledger%3Aentries', '{"tick":1}', 'application/json');

        $received = $this->service('app.binding_handler')->received;
        self::assertCount(1, $received);
        self::assertSame('{"tick":1}', $received[0]->body);
    }

    public function testJobAndBindingReachTheirHandlerServices(): void
    {
        $this->send('POST', '/job/nightly', '{"data":"n"}', 'application/json');
        $this->send('POST', '/cron', '{"tick":1}', 'application/json');

        self::assertSame(['nightly'], array_map(static fn($job) => $job->name, $this->service('app.job_handler')->received));
        self::assertCount(1, $this->service('app.binding_handler')->received);
    }

    public function testAnActorIdWithAnEncodedSlashReachesTheCoreThroughTheCompiledRouter(): void
    {
        $response = $this->send('PUT', '/actors/Foo/x%2Fy/method/run', '{}', 'application/json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('"x\/y"', $response->getContent());
    }

    public function testDaprRoutesWinOverTheApplicationCatchAllAndOtherPathsStayTheApplications(): void
    {
        self::assertSame('', $this->send('GET', '/healthz')->getContent());
        self::assertSame('app page about', $this->send('GET', '/about')->getContent());
    }

    private function service(string $id): object
    {
        return $this->kernel->getContainer()->get('test.service_container')->get($id);
    }

    private function send(string $method, string $uri, string $body = '', string $contentType = ''): Response
    {
        $request = Request::create($uri, $method, content: $body);
        if ($contentType !== '') {
            $request->headers->set('Content-Type', $contentType);
        }

        return $this->kernel->handle($request);
    }
}
