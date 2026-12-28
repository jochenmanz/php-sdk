<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony;

use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeActor;
use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Tests\Fixtures\AppCallback\EchoInvocationHandler;
use Dapr\Tests\Fixtures\Symfony\SymfonyFrameworkKernel;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\ItemInterface;

class SymfonyFrameworkBundleTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private static ?SymfonyFrameworkKernel $sharedKernel = null;

    private const string EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"t","data":{"sku":"a-1"}}';

    private SymfonyFrameworkKernel $kernel;

    #[\Override]
    protected function setUp(): void
    {
        self::$sharedKernel ??= self::bootKernel();
        $this->kernel = self::$sharedKernel;
        foreach (['app.topic_handler', 'app.binding_handler', 'app.job_handler', 'app.any_job_handler'] as $id) {
            $this->service($id)->events = [];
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
                ['pubsub_name' => 'bus', 'topic' => '注文', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => '{cost}$', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'late ', 'handler' => 'app.topic_handler'],
                ['pubsub_name' => 'bus', 'topic' => 'eu/orders', 'handler' => 'app.topic_handler'],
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
            'invocations' => [
                ['method' => 'greet', 'handler' => 'app.invocation_handler'],
                ['method' => 'orders/{id}/a%%3Ab', 'handler' => 'app.invocation_handler', 'http_methods' => ['GET']],
            ],
            'transports' => ['cache' => true],
        ], static function (ContainerBuilder $container): void {
            $container->register('app.invocation_handler', EchoInvocationHandler::class);
        });
        $kernel->boot();

        return $kernel;
    }

    public function testDaprReadsTheConfigurationBesideACatchAllRouteOfTheApp(): void
    {
        $response = $this->send('GET', '/dapr/config');

        self::assertSame(200, $response->getStatusCode());
        $config = json_decode((string) $response->getContent(), true);
        self::assertSame(['Foo'], $config['entities']);
        self::assertSame(['enabled' => true, 'maxStackDepth' => 8], $config['reentrancy']);
        self::assertSame('1h0m0s0us', $config['actorIdleTimeout']);
        self::assertSame('', $this->send('GET', '/healthz')->getContent());
        self::assertSame('app page about', $this->send('GET', '/about')->getContent());
        self::assertSame('app page cron', $this->send('GET', '/cron')->getContent(), 'Dapr calls this path with other methods');
    }

    /**
     * Names that Symfony would read as route syntax or change: braces become a placeholder, a `%name%` pair a parameter, a
     * trailing `$` is stripped as an anchor, a trailing space is trimmed, and a slash adds a segment.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function topics(): iterable
    {
        yield 'plain' => ['bus', 'orders'];
        yield 'space and colon' => ['my bus', 'orders:eu'];
        yield 'braces' => ['bus', 'a{b}'];
        yield 'percent pair' => ['bus', '%name%'];
        yield 'not ASCII' => ['bus', '注文'];
        yield 'braces and trailing dollar' => ['bus', '{cost}$'];
        yield 'trailing space' => ['bus', 'late '];
        yield 'slash' => ['bus', 'eu/orders'];
    }

    #[DataProvider('topics')]
    public function testAnEventReachesTheHandlerServiceWhateverTheNameOfTheTopic(string $pubsub, string $topic): void
    {
        $path = '/dapr/pubsub/' . rawurlencode($pubsub) . '/' . rawurlencode($topic);

        $response = $this->send('POST', $path, self::EVENT, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        self::assertSame(
            [[$pubsub, $topic]],
            array_map(static fn($event): array => [$event->pubsubName, $event->topic], $this->service('app.topic_handler')->events),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function lookalikes(): iterable
    {
        yield 'a topic with braces' => ['/dapr/pubsub/bus/axb'];
        yield 'a topic with a dot' => ['/dapr/pubsub/bus/xzy%7B'];
        yield 'a topic with a slash' => ['/dapr/pubsub/bus/eu/orders'];
    }

    #[DataProvider('lookalikes')]
    public function testAPathThatOnlyLooksLikeACallbackReachesNoHandler(string $path): void
    {
        self::assertSame(404, $this->send('POST', $path, self::EVENT, 'application/cloudevents+json')->getStatusCode());
        self::assertSame([], $this->service('app.topic_handler')->events);
        self::assertSame([], $this->service('app.any_job_handler')->events);
    }

    public function testOtherPathsAreLeftToTheRoutesOfTheApp(): void
    {
        foreach (['/job-board/a/b', '/actors-ui/a/b/method/run', '/hooks/%7Bx%7D/42/items'] as $path) {
            $response = $this->send('POST', $path);

            self::assertSame(404, $response->getStatusCode(), $path);
            self::assertStringNotContainsString('ERR_', (string) $response->getContent(), "Dapr has answered {$path}");
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function bindings(): iterable
    {
        yield 'its name' => ['cron', '/cron'];
        yield 'encoded character' => ['ledger', '/ledger%3Aentries'];
        // Symfony would refuse to compile the router, and every request would fail with it
        yield 'a placeholder named like a generated one' => ['clash', '/hooks/%7Bx%7D/42'];
        yield 'a byte that is not UTF-8' => ['raw-byte', '/raw/%FF'];
    }

    #[DataProvider('bindings')]
    public function testABindingEventReachesTheHandlerServiceWhateverItsRoute(string $name, string $path): void
    {
        self::assertSame(200, $this->send('OPTIONS', $path)->getStatusCode());
        self::assertSame(200, $this->send('POST', $path, '{"tick":1}', 'application/json')->getStatusCode());

        self::assertSame(
            [[$name, '{"tick":1}']],
            array_map(static fn($event): array => [$event->name, $event->body], $this->service('app.binding_handler')->events),
        );
    }

    /**
     * Symfony decodes the path before it matches, so `x%2Fy` looks like two segments to it.
     */
    public function testActorIdsAndJobNamesMayHoldAnEncodedSlash(): void
    {
        $schedule = '"dueTime":"0h0m5s0us","period":"0h0m5s0us","data":null}';
        $method = $this->send('PUT', '/actors/Foo/x%2Fy/method/run', '{}', 'application/json');
        $timer = $this->send('PUT', '/actors/Foo/x%2Fy/method/timer/t', '{"callback":"run",' . $schedule, 'application/json');
        $reminder = $this->send('PUT', '/actors/Foo/x%2Fy/method/remind/r', '{' . $schedule, 'application/json');
        $deactivation = $this->send('DELETE', '/actors/Foo/x%2Fy');
        $this->send('POST', '/job/nightly', '{}', 'application/json');
        $this->send('POST', '/job/a%2Fb', '{}', 'application/json');

        self::assertSame(['"x\/y"', '"x\/y"'], [$method->getContent(), $timer->getContent()]);
        self::assertSame([200, 200], [$reminder->getStatusCode(), $deactivation->getStatusCode()]);
        self::assertSame(['nightly'], array_column($this->service('app.job_handler')->events, 'name'));
        self::assertSame(['a/b'], array_column($this->service('app.any_job_handler')->events, 'name'));
    }

    public function testAnotherAppCanInvokeTheConfiguredMethods(): void
    {
        self::assertSame('["PUT","greet",[]]', $this->send('PUT', '/greet')->getContent());
        self::assertSame('["GET","orders\/{id}\/a%3Ab",{"id":"7"}]', $this->send('GET', '/orders/7/a%3Ab')->getContent());
        self::assertSame(405, $this->send('POST', '/orders/7/a%3Ab')->getStatusCode(), 'Only the listed HTTP methods are served');
    }

    /** The transport only sends, and its exception would end the worker for the others too. */
    public function testMessengerSendsOverDaprAndItsWorkerLeavesThatOut(): void
    {
        $kernel = new SymfonyFrameworkKernel(['transports' => ['messenger' => true, 'cache' => true, 'lock_store' => true]], static function (ContainerBuilder $container): void {
            $container->prependExtensionConfig('framework', ['messenger' => ['transports' => [
                'mails' => 'in-memory://',
                'orders' => 'dapr://pubsub/orders',
            ]]]);
            $container->setAlias('test.consume', 'console.command.messenger_consume_messages')->setPublic(true);
            $container->setAlias('test.orders', 'messenger.transport.orders')->setPublic(true);
            $container->setAlias('test.lock_store', DaprLockStore::class)->setPublic(true);
        });
        try {
            $kernel->boot();
            $consume = new CommandTester($kernel->getContainer()->get('test.consume'));

            // Reached at once, but Messenger looks at it only after it has asked every transport
            self::assertSame(0, $consume->execute(['--all' => true, '--memory-limit' => '1']));

            $kernel->getContainer()->get('test.orders')->send(new Envelope(new \stdClass()));
            $sidecar = $kernel->getContainer()->get('test.service_container')->get(FakeSidecar::class);
            self::assertCount(1, $sidecar->published('orders'));
            $sidecar->respond('POST', '/v1.0-alpha1/lock/lockstore', ['success' => true]);
            self::assertTrue(new LockFactory($kernel->getContainer()->get('test.lock_store'))->createLock('report', autoRelease: false)->acquire());
        } finally {
            $kernel->cleanUp();
        }
    }

    public function testAPoolOfTheAppKeepsItsValuesInTheStateStore(): void
    {
        $cache = $this->service('app.prices');
        $compute = static fn(ItemInterface $item): int => $item->expiresAfter(60)->tag('prices') ? 5 : 0;

        self::assertSame(5, $cache->get('price', $compute));
        self::assertSame(5, $cache->get('price', static fn(): int => self::fail('The value is not in the cache')));
        self::assertStringContainsString('cache%3A', $this->service(FakeSidecar::class)->requests[0]->path);
        $cache->invalidateTags(['prices']);
        self::assertSame(6, $cache->get('price', static fn(): int => 6));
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
