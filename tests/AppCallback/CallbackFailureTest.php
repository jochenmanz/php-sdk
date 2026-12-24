<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\CountingFactory;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * What the sidecar is told when application code fails. Dapr retries after a 500, and drops an event after a 404.
 */
final class CallbackFailureTest extends CallbackTestCase
{
    /** @return iterable<string, array{string}> */
    public static function callbacks(): iterable
    {
        yield 'topic' => ['/topic'];
        yield 'input binding' => ['/binding'];
        yield 'job' => ['/job/nightly'];
        yield 'invoked method' => ['/invoked'];
    }

    #[DataProvider('callbacks')]
    public function testAnExceptionOfTheAppAnswers500WhateverItsTypeAndIsLogged(string $path): void
    {
        // Thrown by the SDK itself, the last two would answer 404 and 400
        foreach ([new RuntimeException('no stock'), new NotFound('gone'), new MalformedRequest('bad')] as $exception) {
            $this->logger->records = [];
            $handler = $this->handler(static fn(DaprAppBuilder $b) => self::register(
                $b,
                static fn(): never => throw $exception,
            ));

            $this->assertFailed($handler, $path, $exception);
        }
    }

    public function testAnExceptionOfTheFallbackAnswers500(): void
    {
        $exception = new RuntimeException('no stock');
        $fallback = new class($exception) implements RequestHandlerInterface {
            public function __construct(
                private readonly Throwable $exception,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };

        $this->assertFailed($this->handler(static fn(DaprAppBuilder $b) => $b->fallback($fallback)), '/app', $exception);
    }

    #[DataProvider('callbacks')]
    public function testAServiceThatIsNoHandlerAnswers500(string $path): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => self::register(
            $b->objectFactory(new CountingFactory(new stdClass())),
            'not.a.handler',
        ));

        self::assertSame(500, $handler->handle($this->request('POST', $path, self::cloudEvent()))->getStatusCode());
    }

    public function testAHandlerServiceIsCreatedForTheFirstEventAndThenReused(): void
    {
        $topic = new RecordingTopicHandler();
        $services = new CountingFactory($topic);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => self::register($b->objectFactory($services), 'app.orders'));
        $handler->handle($this->request('GET', '/dapr/subscribe'));
        self::assertSame([], $services->requested);

        $handler->handle($this->request('POST', '/topic', self::cloudEvent()));
        $handler->handle($this->request('POST', '/topic', self::cloudEvent()));

        self::assertSame(['app.orders'], $services->requested);
        self::assertCount(2, $topic->events);
    }

    private static function register(DaprAppBuilder $builder, \Closure|string $handler): void
    {
        $builder
            ->topic(new Subscription('ps', 't', '/topic'), $handler)
            ->binding('binding', $handler)
            ->job('nightly', $handler)
            ->invocation('invoked', $handler);
    }

    private function assertFailed(DaprAppHandler $handler, string $path, Throwable $exception): void
    {
        $response = $handler->handle($this->request('POST', $path, self::cloudEvent()));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
        self::assertSame([$exception], array_column(array_column($this->logger->errors(), 2), 'exception'));
    }
}
