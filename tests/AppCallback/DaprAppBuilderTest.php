<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;
use Dapr\Client\DaprClient;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What an application gets from `DaprAppBuilder` before it configures anything.
 */
final class DaprAppBuilderTest extends TestCase
{
    public function testHandlerClassesReceiveTheClientWithoutRegisteringIt(): void
    {
        $sidecar = new FakeSidecar();
        $handler = new class($sidecar->client()) implements InvocationHandler {
            public function __construct(
                private readonly DaprClient $dapr,
            ) {}

            #[\Override]
            public function handle(InvocationEvent $event): mixed
            {
                $this->dapr->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $event->data);

                return null;
            }
        };
        $app = new DaprAppBuilder()->daprClient($sidecar->client())->invocation('order', $handler::class)->build();

        self::assertSame(200, self::order($app)->getStatusCode());
        self::assertCount(1, $sidecar->published('orders'));
    }

    public function testAFailingCallbackIsWrittenToTheErrorLog(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'dapr-log-');
        $previous = ini_set('error_log', $log);
        try {
            $app = new DaprAppBuilder()
                ->invocation('order', static fn(): never => throw new RuntimeException('no stock'))
                ->build();
            self::assertSame(500, self::order($app)->getStatusCode());

            self::assertStringContainsString(
                '[dapr] Dapr callback failed: no stock [RuntimeException in ' . __FILE__,
                (string) file_get_contents($log),
            );
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function testAStatefulActorNeedsNoWiring(): void
    {
        $sidecar = new FakeSidecar();
        $app = new DaprAppBuilder()
            ->actors(['CallbackActor' => CallbackActor::class])
            ->daprClient($sidecar->client())
            ->build();

        $bump = new ServerRequest('PUT', '/actors/CallbackActor/builder/method/bump');

        self::assertSame('1', (string) $app->handle($bump)->getBody());
        self::assertSame('2', (string) $app->handle($bump)->getBody());
    }

    private static function order(DaprAppHandler $app): \Psr\Http\Message\ResponseInterface
    {
        return $app->handle(
            new ServerRequest('POST', '/order', ['Content-Type' => 'application/json'], '{"id":1}'),
        );
    }
}
