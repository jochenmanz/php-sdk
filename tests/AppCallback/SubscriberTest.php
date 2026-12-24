<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\RoutingRule;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Tests\Fixtures\Laravel\Application;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[Subscription('bus', 'orders', deadLetterTopic: 'dead', rules: [new RoutingRule('event.type == "paid"', '/orders/paid')])]
#[Subscription('bus', '100%', bulkSubscribe: new BulkSubscribe(maxMessagesCount: 5))]
final class DeclaredTopicsHandler implements TopicHandler
{
    /** @var list<string> */
    public static array $received = [];

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        self::$received[] = $event->topic . ':' . $event->event->data['id'];

        return null;
    }
}

final class UndeclaredTopicHandler implements TopicHandler
{
    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        return null;
    }
}

#[Subscription('bus', 'orders')]
final class NoTopicHandler {}

final class InvokedOrders implements InvocationHandler
{
    #[\Override]
    public function handle(InvocationEvent $event): mixed
    {
        return $event->parameters['id'];
    }
}

class SubscriberTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private const array DISCOVERY = [
        [
            'pubsubname' => 'bus',
            'topic' => 'orders',
            'routes' => [
                'rules' => [['match' => 'event.type == "paid"', 'path' => '/orders/paid']],
                'default' => '/dapr/pubsub/bus/orders',
            ],
            'deadLetterTopic' => 'dead',
        ],
        [
            'pubsubname' => 'bus',
            'topic' => '100%',
            'route' => '/dapr/pubsub/bus/100%25',
            'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 5],
        ],
    ];

    #[\Override]
    protected function setUp(): void
    {
        DeclaredTopicsHandler::$received = [];
    }

    public function testAHandlerClassReceivesEveryTopicItDeclares(): void
    {
        $handler = new DaprAppBuilder()->subscriber(DeclaredTopicsHandler::class)->build();

        self::assertSame(self::DISCOVERY, json_decode(
            (string) $handler->handle(new ServerRequest('GET', '/dapr/subscribe'))->getBody(),
            true,
        ));

        $event = ['specversion' => '1.0', 'id' => '1', 'source' => 's', 'type' => 't', 'data' => ['id' => 'o-1']];
        $handler->handle(new ServerRequest('POST', '/orders/paid', body: json_encode($event)));
        $handler->handle(new ServerRequest('POST', '/dapr/pubsub/bus/100%25', body: json_encode([
            'entries' => [['entryId' => 'a', 'event' => $event]],
        ])));

        self::assertSame(['orders:o-1', '100%:o-1'], DeclaredTopicsHandler::$received);
    }

    #[DataProvider('unusableHandlers')]
    public function testAClassThatCannotSubscribeIsRefusedWhenItIsRegistered(string $class, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DaprAppBuilder()->subscriber($class);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unusableHandlers(): iterable
    {
        yield 'missing attribute' => [UndeclaredTopicHandler::class, 'does not declare a topic'];
        yield 'not a TopicHandler' => [NoTopicHandler::class, 'TopicHandler'];
        yield 'missing class' => ['App\Missing', 'TopicHandler'];
    }

    public function testSymfonySubscribesAutoconfiguredHandlerServices(): void
    {
        $kernel = new SymfonyBridgeKernel(
            ['subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'other', 'handler' => 'app.topic_handler']]],
            static function (ContainerBuilder $container): void {
                $container->register('app.declared', DeclaredTopicsHandler::class)->setAutoconfigured(true);
                $container->register('app.manual', DeclaredTopicsHandler::class);
                $container->setAlias('test.handler', DaprAppHandler::class)->setPublic(true);
            },
        );
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $other = ['pubsubname' => 'bus', 'topic' => 'other', 'route' => '/dapr/pubsub/bus/other'];
            $handler = $container->get('test.handler');

            self::assertSame([$other, ...self::DISCOVERY], json_decode(
                (string) $handler->handle(new ServerRequest('GET', '/dapr/subscribe'))->getBody(),
                true,
            ));

            $event = ['specversion' => '1.0', 'id' => '1', 'source' => 's', 'type' => 't', 'data' => ['id' => 'o-1']];
            $handler->handle(new ServerRequest('POST', '/dapr/pubsub/bus/orders', body: json_encode($event)));
            self::assertSame(['orders:o-1'], DeclaredTopicsHandler::$received);
        } finally {
            $kernel->cleanUp();
        }
    }

    public function testAConfiguredTopicTakesThePlaceOfTheHandlersOwnDeclaration(): void
    {
        $laravel = new Application(['dapr' => ['subscriptions' => [
            DeclaredTopicsHandler::class,
            ['pubsub_name' => 'bus', 'topic' => 'orders', 'route' => '/a', 'handler' => DeclaredTopicsHandler::class],
        ]]]);
        new DaprServiceProvider($laravel)->register();
        $laravel->instance(LoggerInterface::class, new NullLogger());
        $_ENV['SUBSCRIBER_TEST_BUS'] = 'bus';
        $kernel = new SymfonyBridgeKernel(
            ['subscriptions' => [
                ['pubsub_name' => '%env(SUBSCRIBER_TEST_BUS)%', 'topic' => 'orders', 'route' => '/a', 'handler' => 'app.declared'],
                ['pubsub_name' => 'bus', 'topic' => '100%%', 'route' => '/b', 'handler' => 'app.declared'],
            ]],
            static function (ContainerBuilder $container): void {
                $container->register('app.declared', DeclaredTopicsHandler::class)->setAutoconfigured(true);
                $container->setAlias('test.handler', DaprAppHandler::class)->setPublic(true);
            },
        );
        try {
            $kernel->boot();
            self::assertSame(['100% on /dapr/pubsub/bus/100%25', 'orders on /a'], self::routes($laravel->make(DaprAppHandler::class)));
            self::assertSame(['orders on /a', '100% on /b'], self::routes($kernel->getContainer()->get('test.handler')));
        } finally {
            unset($_ENV['SUBSCRIBER_TEST_BUS']);
            $kernel->cleanUp();
        }
    }

    public function testATopicRegisteredWithTheBuilderReplacesTheDeclarationToo(): void
    {
        $handler = new DaprAppBuilder()
            ->subscriber(DeclaredTopicsHandler::class)
            ->topic(new Subscription('bus', 'orders', '/a'), new DeclaredTopicsHandler())
            ->build();

        self::assertSame(['100% on /dapr/pubsub/bus/100%25', 'orders on /a'], self::routes($handler));
    }

    /** @return list<string> the topics and routes that Dapr is told */
    private static function routes(DaprAppHandler $handler): array
    {
        $discovery = $handler->handle(new ServerRequest('GET', '/dapr/subscribe'));

        return array_map(
            static fn(array $topic): string => $topic['topic'] . ' on ' . ($topic['route'] ?? $topic['routes']['default']),
            json_decode((string) $discovery->getBody(), true),
        );
    }

    public function testFrameworksServeInvokedMethodsBehindTheAppToken(): void
    {
        $invocations = [['method' => 'orders/{id}', 'handler' => 'app.invoked', 'http_methods' => ['GET', 'POST']]];
        $laravel = new Application(['dapr' => ['invocations' => $invocations]]);
        new DaprServiceProvider($laravel)->register();
        $laravel->instance('app.invoked', new InvokedOrders());
        $laravel->instance(LoggerInterface::class, new NullLogger());
        $kernel = new SymfonyBridgeKernel(['invocations' => $invocations], static function (ContainerBuilder $container): void {
            $container->register('app.invoked', InvokedOrders::class);
            $container->setAlias('test.handler', DaprAppHandler::class)->setPublic(true);
        });
        putenv('APP_API_TOKEN=secret');
        try {
            $kernel->boot();
            foreach ([
                $laravel->make(DaprAppHandler::class),
                $kernel->getContainer()->get('test.handler'),
            ] as $handler) {
                $token = ['dapr-api-token' => 'secret'];
                self::assertSame(401, $handler->handle(new ServerRequest('GET', '/orders/7'))->getStatusCode());
                self::assertSame(
                    '"7"',
                    (string) $handler->handle(new ServerRequest('GET', '/orders/7', $token))->getBody(),
                );
            }
        } finally {
            putenv('APP_API_TOKEN');
            $kernel->cleanUp();
        }
    }

    #[DataProvider('invalidInvocations')]
    public function testLaravelRefusesAnInvalidInvocation(array $invocation, string $key): void
    {
        $app = new Application(['dapr' => ['invocations' => [$invocation]]]);
        new DaprServiceProvider($app)->register();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("dapr.invocations[0].{$key}");
        $app->make(AppCallbacks::class);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInvocations(): iterable
    {
        yield 'missing method' => [['handler' => 'x'], 'method'];
        yield 'missing handler' => [['method' => 'x'], 'handler'];
        yield 'empty HTTP methods' => [['method' => 'x', 'handler' => 'x', 'http_methods' => []], 'http_methods'];
    }
}
