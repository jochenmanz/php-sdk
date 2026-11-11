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
class SymfonyFrameworkBundleTest extends TestCase
{
    private SymfonyFrameworkKernel $kernel;

    #[\Override]
    protected function setUp(): void
    {
        $this->kernel = new SymfonyFrameworkKernel([
            'actors' => [['class' => SymfonyBridgeActor::class, 'type' => 'Foo']],
            'actors_config' => ['idle_timeout' => 3600, 'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8]],
            'subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'orders', 'handler' => 'app.topic_handler']],
            'bindings' => [['name' => 'cron', 'handler' => 'app.binding_handler']],
            'jobs' => [['name' => 'nightly', 'handler' => 'app.job_handler'], ['name' => '*', 'handler' => 'app.any_job_handler']],
        ]);
        $this->kernel->boot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->kernel->cleanUp();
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
