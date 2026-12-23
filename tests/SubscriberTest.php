<?php

declare(strict_types=1);

use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\CloudEvent;
use Dapr\PubSub\RoutingRule;
use Dapr\PubSub\Subscription;
use Fixtures\Laravel\Application;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

enum SubscriberOrderStatus: string
{
    case Paid = 'paid';
}

final readonly class SubscriberOrder
{
    public function __construct(
        public string $id,
        public int $quantity = 1,
        public ?SubscriberOrderStatus $status = null,
        public ?DateTimeImmutable $placedAt = null,
        public ?DateInterval $within = null,
    ) {}
}

#[Subscription('bus', 'orders', deadLetterTopic: 'dead', rules: [new RoutingRule('event.type == "paid"', '/orders/paid')])]
#[Subscription('bus', '100%', bulkSubscribe: new BulkSubscribe(maxMessagesCount: 5))]
final class DeclaredTopicsHandler implements TopicHandler
{
    /** @var list<string> */
    public static array $received = [];

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        self::$received[] = $event->topic . ':' . $event->dataAs(SubscriberOrder::class)->id;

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

class SubscriberTest extends TestCase
{
    use \Dapr\Mocks\CleanDaprEnvironment;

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
        $bulk = $handler->handle(new ServerRequest('POST', '/dapr/pubsub/bus/100%25', body: json_encode([
            'entries' => [
                ['entryId' => 'a', 'event' => $event],
                ['entryId' => 'b', 'event' => ['data' => ['quantity' => 2]] + $event],
            ],
        ])));

        self::assertSame(['orders:o-1', '100%:o-1'], DeclaredTopicsHandler::$received);
        self::assertSame(
            ['SUCCESS', 'RETRY'],
            array_column(json_decode((string) $bulk->getBody(), true)['statuses'], 'status'),
        );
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
        yield 'no attribute' => [UndeclaredTopicHandler::class, 'declares no topic'];
        yield 'no topic handler' => [NoTopicHandler::class, 'TopicHandler'];
        yield 'no class' => ['App\Missing', 'TopicHandler'];
    }

    public function testLaravelTakesHandlerClassesNextToConfiguredSubscriptions(): void
    {
        $app = new Application(['dapr' => [
            'subscriptions' => [
                DeclaredTopicsHandler::class,
                ['pubsub_name' => 'bus', 'topic' => 'other', 'handler' => UndeclaredTopicHandler::class],
            ],
        ]]);
        new \Dapr\Bridge\Laravel\DaprServiceProvider($app)->register();
        $topics = $app->make(AppCallbacks::class)->topics();

        self::assertSame(
            ['orders', '100%', 'other'],
            array_map(static fn($topic): string => $topic->subscription->topic, $topics),
        );
        self::assertNotNull($topics[0]->handler);
    }

    public function testSymfonySubscribesAutoconfiguredHandlerServices(): void
    {
        $kernel = new SymfonyBridgeKernel(
            ['subscriptions' => [['pubsub_name' => 'bus', 'topic' => 'other', 'handler' => 'app.topic_handler']]],
            static function (ContainerBuilder $container): void {
                $container->register('app.declared', DeclaredTopicsHandler::class)->setAutoconfigured(true);
                $container->register('app.manual', DeclaredTopicsHandler::class);
                $container->setAlias('test.handler', \Dapr\AppCallback\DaprAppHandler::class)->setPublic(true);
                $container
                    ->setAlias('test.pubsub_configuration', \Dapr\PubSub\PubSubConfiguration::class)
                    ->setPublic(true);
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
            self::assertCount(3, $container->get('test.pubsub_configuration')->subscriptions);

            $event = ['specversion' => '1.0', 'id' => '1', 'source' => 's', 'type' => 't', 'data' => ['id' => 'o-1']];
            $handler->handle(new ServerRequest('POST', '/dapr/pubsub/bus/orders', body: json_encode($event)));
            self::assertSame(['orders:o-1'], DeclaredTopicsHandler::$received);
        } finally {
            $kernel->cleanUp();
        }
    }

    public function testEveryCallbackEventBuildsItsPayloadAsAClass(): void
    {
        $data = ['id' => 'o-1', 'quantity' => 3, 'status' => 'paid', 'placedAt' => '2026-01-02T03:04:05Z'];
        $expected = new SubscriberOrder('o-1', 3, SubscriberOrderStatus::Paid, new DateTimeImmutable('2026-01-02T03:04:05Z'));
        $cloudEvent = new CloudEvent();
        $cloudEvent->data = $data;

        self::assertEquals($expected, new TopicEvent('bus', 'orders', $cloudEvent)->dataAs(SubscriberOrder::class));
        self::assertEquals($expected, new JobEvent('job', $data, '')->dataAs(SubscriberOrder::class));
        self::assertEquals($expected, new BindingEvent('cron', $data, '', null)->dataAs(SubscriberOrder::class));
        self::assertEquals(
            $expected,
            new InvocationEvent('order', 'POST', $data, '', null)->dataAs(SubscriberOrder::class),
        );
    }

    #[DataProvider('misfits')]
    public function testAPayloadThatDoesNotFitTheClassIsMalformed(mixed $data): void
    {
        $this->expectException(MalformedRequest::class);
        $this->expectExceptionMessage(SubscriberOrder::class);

        new JobEvent('job', $data, '')->dataAs(SubscriberOrder::class);
    }

    /** @return iterable<string, array{mixed}> */
    public static function misfits(): iterable
    {
        yield 'no payload' => [null];
        yield 'text' => ['not json'];
        yield 'a missing field' => [['quantity' => 1]];
        yield 'a field of another type' => [['id' => ['nested']]];
        yield 'an unknown enum value' => [['id' => '1', 'status' => 'lost']];
        yield 'a fraction where an integer belongs' => [['id' => '1', 'quantity' => 1.5]];
        yield 'a fraction in text' => [['id' => '1', 'quantity' => '1.5']];
        yield 'a timezone that is no text' => [['id' => '1', 'placedAt' => ['date' => '2026-01-01', 'timezone' => "x\0y"]]];
        yield 'an unreadable interval' => [['id' => '1', 'within' => 'nope']];
        yield 'an unknown timezone' => [
            ['id' => '1', 'placedAt' => ['date' => '2026-01-01', 'timezone' => 'Mars/Base']],
        ];
        yield 'an unreadable date' => [['id' => '1', 'placedAt' => 'yesterdayish?']];
    }

    #[DataProvider('unbuildableTypes')]
    public function testATypeThatCannotBeBuiltIsTheAppsMistakeNotThePayloads(string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JobEvent('job', [], '')->dataAs($type);
    }

    /** @return iterable<string, array{string}> */
    public static function unbuildableTypes(): iterable
    {
        yield 'no class' => ['App\Missing'];
        yield 'an interface' => [TopicHandler::class];
        yield 'an abstract class' => [\Dapr\Actors\AbstractActor::class];
    }

    public function testDatesAndEnumsAreTypesToo(): void
    {
        self::assertSame(SubscriberOrderStatus::Paid, new JobEvent('job', 'paid', '')->dataAs(SubscriberOrderStatus::class));
        self::assertSame(
            '2026',
            new JobEvent('job', '2026-01-02T03:04:05Z', '')->dataAs(DateTimeInterface::class)->format('Y'),
        );
        self::assertSame(2, new JobEvent('job', ['id' => '1', 'quantity' => 2.0], '')->dataAs(SubscriberOrder::class)->quantity);
    }

    public function testMetadataReachesTheSidecarAsText(): void
    {
        self::assertSame(
            ['rawPayload' => 'true', 'ttl' => '5'],
            new Subscription('bus', 'orders', metadata: ['rawPayload' => true, 'ttl' => 5])->jsonSerialize()['metadata'],
        );
    }
}
