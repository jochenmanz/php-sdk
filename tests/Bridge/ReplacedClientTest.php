<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Closure;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use Dapr\Tests\Fixtures\Laravel\Application;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The guide tells applications to put the client of a `FakeSidecar` into the container for their tests. Everything that
 * calls the sidecar must then use it.
 */
final class ReplacedClientTest extends TestCase
{
    private const array ACTORS = [['class' => CallbackActor::class, 'type' => 'CallbackActor']];

    private static ?SymfonyBridgeKernel $kernel = null;

    #[\Override]
    protected function tearDown(): void
    {
        self::$kernel?->cleanUp();
        self::$kernel = null;
    }

    /** @return iterable<string, array{Closure(DaprClient): ContainerInterface, string}> */
    public static function containers(): iterable
    {
        yield 'Laravel' => [static function (DaprClient $client): ContainerInterface {
            $app = new Application(['dapr' => ['actors' => self::ACTORS]]);
            new DaprServiceProvider($app)->register();
            $app->instance(DaprClient::class, $client);

            return $app;
        }, ''];
        yield 'Symfony' => [static function (DaprClient $client): ContainerInterface {
            $kernel = self::$kernel = new SymfonyBridgeKernel(
                ['actors' => self::ACTORS],
                static function (ContainerBuilder $container): void {
                    $container->register(DaprClient::class, DaprClient::class)->setSynthetic(true)->setPublic(true);
                    foreach ([StateHandler::class, DaprAppHandler::class] as $service) {
                        $container->setAlias("test.{$service}", $service)->setPublic(true);
                    }
                },
            );
            $kernel->boot();
            $kernel->getContainer()->set(DaprClient::class, $client);

            return $kernel->getContainer();
        }, 'test.'];
    }

    /** @param Closure(DaprClient): ContainerInterface $container */
    #[DataProvider('containers')]
    public function testHandlersAndActorsUseTheReplacedClient(Closure $container, string $prefix): void
    {
        $sidecar = new FakeSidecar()->respond('POST', '/v1.0/actors/CallbackActor/other/method/whoAmI', 'other');
        $services = $container($sidecar->client());

        $services->get($prefix . StateHandler::class)->save('statestore', new StateItem('a', 1));
        $answer = $services->get($prefix . DaprAppHandler::class)->handle(new ServerRequest(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));

        self::assertSame('"other"', (string) $answer->getBody());
        self::assertSame(
            ['/v1.0/state/statestore', '/v1.0/actors/CallbackActor/other/method/whoAmI'],
            array_map(static fn(RecordedRequest $request): string => $request->path, $sidecar->requests),
        );
        self::assertSame(['turn-1'], (array) $sidecar->requests[1]->headers['dapr-reentrancy-id']);
    }
}
