<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use PHPUnit\Framework\Attributes\TestWith;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Tests\Fixtures\Laravel\Application;
use Dapr\Tests\Fixtures\Laravel\MarkResponse;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class LaravelRoutesTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const string EVENT = '{"specversion":"1.0","id":"e1","source":"test","type":"t","datacontenttype":"application/json","data":{"sku":"a-1"}}';

    public function testTheRoutesTakeTheConfiguredMiddleware(): void
    {
        $app = $this->boot(['middleware' => ['dapr.mark']]);
        $app->router()->aliasMiddleware('dapr.mark', MarkResponse::class);

        self::assertSame('yes', $app->send('GET', '/healthz')->headers->get('X-Marked'));
    }

    #[TestWith(['web'])]
    #[TestWith([['name' => 'web']])]
    #[TestWith([[7]])]
    public function testMiddlewareIsAListOfNames(mixed $middleware): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('dapr.routes.middleware must be a list');
        $this->boot(['middleware' => $middleware]);
    }

    public function testTheRoutesCanBeTurnedOff(): void
    {
        self::assertCount(0, $this->boot(['enabled' => false])->router()->getRoutes());
    }

    /** @return iterable<string, array{string, string}> */
    public static function topics(): iterable
    {
        yield 'space and colon' => ['my bus', 'orders:eu'];
        yield 'slash, braces and trailing dollar' => ['bus/main', '{orders}$'];
        yield 'trailing space' => ['bus', 'late '];
    }

    #[DataProvider('topics')]
    public function testAnEventReachesTheHandlerWhateverTheNameOfTheTopic(string $pubsub, string $topic): void
    {
        $app = $this->boot(subscriptions: [['pubsub_name' => $pubsub, 'topic' => $topic, 'handler' => 'app.named-handler']]);
        $app->singleton('app.named-handler', RecordingTopicHandler::class);
        $path = '/dapr/pubsub/' . rawurlencode($pubsub) . '/';

        $response = $app->send('POST', $path . rawurlencode($topic), self::EVENT, 'application/cloudevents+json');

        self::assertSame('{"status":"SUCCESS"}', $response->getContent());
        [$event] = $app->make('app.named-handler')->events;
        self::assertSame([$pubsub, $topic], [$event->pubsubName, $event->topic]);
        $this->expectException(NotFoundHttpException::class);
        $app->send('POST', $path . 'different', self::EVENT);
    }

    /**
     * @param array<string, mixed> $routes
     * @param list<array<string, mixed>> $subscriptions
     */
    private function boot(array $routes = [], array $subscriptions = []): Application
    {
        $app = new Application(['dapr' => ['subscriptions' => $subscriptions, 'routes' => $routes]]);
        $provider = new DaprServiceProvider($app);
        $provider->register();
        $provider->boot();

        return $app;
    }
}
