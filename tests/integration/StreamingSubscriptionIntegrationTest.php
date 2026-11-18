<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DeliveryStatus;
use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\GrpcException;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseAlpha1;
use Dapr\PubSub\GrpcTopicEventStream;
use Dapr\PubSub\StreamingMessage;
use Dapr\PubSub\StreamingSubscription;
use PHPUnit\Framework\TestCase;

final class StreamingSubscriptionIntegrationTest extends TestCase
{
    public function testSignalCancellationOfAnIdleStreamHasABoundedDeadline(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            pcntl_async_signals(true);
            $subscription = \Dapr\PubSub\StreamingSubscription::connect(
                \Dapr\Client\Grpc\GrpcConnection::fromEnvironment(),
                'pubsub',
                'sdk-idle-cancel-' . getmypid(),
                timeout: 2.0,
            );
            pcntl_signal(SIGTERM, static function () use ($subscription): void {
                echo "SIGNAL\n";
                $subscription->cancel();
            });
            echo "READY\n";
            $delivered = $subscription->processNext(static fn(): \Dapr\AppCallback\DeliveryStatus => \Dapr\AppCallback\DeliveryStatus::SUCCESS);
            echo $delivered ? "UNEXPECTED_DELIVERY\n" : "CANCELLED\n";
            PHP;
        $worker = proc_open(
            [PHP_BINARY, '-r', $script, __DIR__ . '/../../vendor/autoload.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($worker);
        try {
            stream_set_timeout($pipes[1], 5);
            self::assertSame("READY\n", fgets($pipes[1]), 'The subscriber must initialize before signalling it.');
            // Give the subscriber time to enter the native read with no publisher on this unique topic.
            usleep(100_000);
            self::assertTrue(proc_terminate($worker, SIGTERM));
            self::assertSame("SIGNAL\n", fgets($pipes[1]), 'The deadline must let PHP dispatch the pending signal.');
            self::assertSame("CANCELLED\n", fgets($pipes[1]), 'Cancellation must return without dispatching a delivery.');
        } finally {
            if (proc_get_status($worker)['running']) {
                proc_terminate($worker, SIGKILL);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($worker);
        }
    }

    public function testRetryRedeliversAndDropCompletesBeforeCancellation(): void
    {
        $topic = 'php-stream-retry-' . bin2hex(random_bytes(8));
        $connection = GrpcConnection::fromEnvironment(timeout: 3.0);
        $subscription = new StreamingSubscription(
            new GrpcTopicEventStream($connection->bidiStream(
                '/dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1',
                SubscribeTopicEventsResponseAlpha1::class,
                timeout: 20.0,
            )),
            'pubsub',
            $topic,
        );
        $publisher = proc_open(
            [
                PHP_BINARY,
                '-r',
                'require $argv[1]; usleep(500000); \\Dapr\\Client\\DaprGrpcClient::fromEnvironment(timeout: 2.0)->publish("pubsub", $argv[2], "retry-me", "text/plain");',
                __DIR__ . '/../../vendor/autoload.php',
                $topic,
            ],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($publisher);
        $firstId = '';
        try {
            self::assertTrue($subscription->processNext(static function (StreamingMessage $message) use (
                &$firstId,
            ): DeliveryStatus {
                $firstId = $message->id;
                self::assertSame('retry-me', $message->data);
                return DeliveryStatus::RETRY;
            }));
            self::assertTrue($subscription->processNext(static function (StreamingMessage $message) use (
                &$firstId,
                $subscription,
            ): DeliveryStatus {
                self::assertSame($firstId, $message->id);
                self::assertSame('retry-me', $message->data);
                $subscription->cancel();
                return DeliveryStatus::DROP;
            }));
            self::assertFalse($subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS));
        } finally {
            $subscription->cancel();
            proc_terminate($publisher);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($publisher);
        }
    }

    public function testRealRuntimeTerminalFailureIsPropagated(): void
    {
        $subscription = StreamingSubscription::connect(
            GrpcConnection::fromEnvironment(),
            'missing-stream-component',
            'topic',
        );
        $this->expectException(\Dapr\Exceptions\GrpcException::class);
        try {
            $subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS);
        } finally {
            $subscription->cancel();
        }
    }

    public function testStreamingUsesConnectionAuthenticationMetadata(): void
    {
        $endpoint = getenv('DAPR_TEST_AUTH_GRPC_ENDPOINT');
        $token = getenv('DAPR_TEST_AUTH_TOKEN');
        if ($endpoint === false || $token === false) {
            self::markTestSkipped('Set the protected sidecar endpoint and token to verify streaming authentication.');
        }
        $parts = parse_url(str_contains($endpoint, '://') ? $endpoint : 'http://' . $endpoint);
        self::assertIsArray($parts);
        foreach ([$token, 'incorrect-token'] as $candidate) {
            $connection = new GrpcConnection(new SidecarConfig(
                grpcHost: $parts['host'],
                grpcPort: (string) $parts['port'],
                apiToken: $candidate,
            ));
            $subscription = StreamingSubscription::connect(
                $connection,
                'missing-stream-component',
                'topic',
                rpcMetadata: ['Dapr-Api-Token' => ['cannot-override']],
            );
            try {
                $subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS);
                self::fail('The missing component must return a terminal error.');
            } catch (GrpcException $error) {
                if ($candidate === $token) {
                    self::assertNotContains($error->grpcStatus, [7, 16]);
                } else {
                    self::assertContains($error->grpcStatus, [7, 16]);
                }
            } finally {
                $subscription->cancel();
            }
        }
    }

    public function testRealRuntimeDeliversCloudEventAndRawBytesWithoutHttpCallbacks(): void
    {
        foreach (['{"value":42}', "\x00\xff\x01"] as $payload) {
            $topic = 'php-stream-' . bin2hex(random_bytes(8));
            $connection = GrpcConnection::fromEnvironment(timeout: 3.0);
            // Bound this integration operation; application subscriptions omit the optional overall deadline.
            $subscription = new StreamingSubscription(
                new GrpcTopicEventStream($connection->bidiStream(
                    '/dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1',
                    SubscribeTopicEventsResponseAlpha1::class,
                    timeout: 10.0,
                )),
                'pubsub',
                $topic,
            );
            $script = <<<'PHP'
                require $argv[1];
                $client = \Dapr\Client\DaprGrpcClient::fromEnvironment(timeout: 2.0);
                usleep(300000);
                for ($i = 0; $i < 10; ++$i) {
                    $client->publish('pubsub', $argv[2], base64_decode($argv[3]), $argv[4]);
                    usleep(200000);
                }
                PHP;
            $contentType = $payload[0] === '{' ? 'application/json' : 'application/octet-stream';
            $publisher = proc_open(
                [
                    PHP_BINARY,
                    '-r',
                    $script,
                    __DIR__ . '/../../vendor/autoload.php',
                    $topic,
                    base64_encode($payload),
                    $contentType,
                ],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($publisher);
            try {
                self::assertTrue($subscription->processNext(static function (StreamingMessage $message) use (
                    $payload,
                    $topic,
                ): DeliveryStatus {
                    self::assertSame($payload, $message->data);
                    self::assertSame($topic, $message->topic);
                    self::assertSame('pubsub', $message->pubsubName);
                    self::assertSame('1.0', $message->specVersion);
                    self::assertNotSame('', $message->id);
                    return DeliveryStatus::SUCCESS;
                }));
                $subscription->cancel();
                self::assertFalse($subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS));
            } finally {
                $subscription->cancel();
                proc_terminate($publisher);
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($publisher);
            }
        }
    }
}
