<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\HeaderFields;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Worker\Internal\RemoteApp;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** Objects end up in dumps, error reports and logs as a whole, so they must not show the secrets they hold. */
final class SecretsInDumpsTest extends TestCase
{
    private const string SECRET = 'do-not-show-me';

    #[\Override]
    protected function setUp(): void
    {
        putenv('DAPR_API_TOKEN=' . self::SECRET);
        putenv('APP_API_TOKEN=' . self::SECRET);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('DAPR_API_TOKEN');
        putenv('APP_API_TOKEN');
        gc_collect_cycles(); // The scheduler counts the dropped "call in flight" until PHP collects it.
    }

    /** @return iterable<string, array{Closure(): object}> */
    public static function holders(): iterable
    {
        $registry = static fn(): Registry => new Registry()->activity('Charge', static fn(): int => 1);
        yield 'sidecar configuration' => [SidecarConfig::fromEnvironment(...)];
        yield 'client' => [static fn(): DaprClient => DaprClient::create()];
        yield 'token check' => [static fn(): TokenAuth => new TokenAuth(self::SECRET)];
        yield 'app builder' => [static fn(): object => new DaprAppBuilder()->workflows($registry(), self::SECRET)];
        yield 'app handler' => [static fn(): object => new DaprAppBuilder()->workflows($registry(), self::SECRET)->build()];
        yield 'dispatching worker' => [static fn(): object => WorkflowWorker::dispatchingTo('http://127.0.0.1:1')];
        yield 'forwarding worker' => [static fn(): object => new RemoteApp('http://127.0.0.1:1', 1.0)];
        yield 'cache pool' => [static fn(): object => new DaprCachePool(
            DaprClient::create()->state,
            serializationKey: self::SECRET,
        )];
        yield 'gRPC channel' => [static fn(): object => new Channel(new GrpcServer()->client, self::SECRET)];
        yield 'transport' => [static fn(): object => new CurlTransport(SidecarConfig::fromEnvironment())];
        yield 'call in flight' => [static fn(): object => new CurlTransport(SidecarConfig::fromEnvironment(1))->request('GET', '/x')];
        yield 'header fields' => [static fn(): object => new HeaderFields(['Authorization' => self::SECRET], self::SECRET)];
        yield 'failed call' => [static function (): Throwable {
            putenv('DAPR_HTTP_PORT=1');
            try {
                DaprClient::create()->state->get('store', 'key');
            } catch (DaprException $failure) {
                return $failure;
            } finally {
                putenv('DAPR_HTTP_PORT');
            }
            self::fail('Nothing listens on port 1');
        }];
    }

    /** @param Closure(): object $holder */
    #[DataProvider('holders')]
    public function testDumpsHaveNoSecrets(Closure $holder): void
    {
        $object = $holder();

        self::assertFalse(str_contains(print_r($object, true), self::SECRET), 'print_r() shows the secret');
        self::assertFalse(
            str_contains((string) json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR), self::SECRET),
            'json_encode() shows the secret',
        );
    }

    public function testADumpedFailureStillExplainsItself(): void
    {
        $dump = print_r(new DaprException('No such store', previous: new RuntimeException('cause'), statusCode: 400), true);

        self::assertStringContainsString('No such store', $dump);
        self::assertStringContainsString('RuntimeException: cause', $dump);
        self::assertStringContainsString('400', $dump);
        self::assertStringContainsString('NOT_FOUND', print_r(new GrpcException(GrpcStatus::NOT_FOUND, ''), true));
        self::assertArrayHasKey('status', new GrpcException(GrpcStatus::NOT_FOUND, '')->__debugInfo());
    }
}
