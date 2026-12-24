<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\Internal\LazyHandler;
use Dapr\AppCallback\Internal\ObjectFactoryHandlerResolver;
use Dapr\Exceptions\ObjectCreationFailed;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;

final class GreetingHandler
{
    public function __construct(
        public readonly LoggerInterface $logger,
    ) {}
}

class HandlerResolverTest extends TestCase
{
    public function testIdentifierIsNotResolvedUntilFirstUseAndThenOnlyOnce(): void
    {
        $resolver = new class implements HandlerResolver {
            /** @var list<string> */
            public array $requested = [];

            #[\Override]
            public function resolve(string $id): object
            {
                $this->requested[] = $id;

                return new stdClass();
            }
        };

        $lazy = new LazyHandler('orders.handler');
        self::assertSame([], $resolver->requested);

        $first = $lazy->resolve($resolver);
        $second = $lazy->resolve($resolver);

        self::assertSame($first, $second);
        self::assertSame(['orders.handler'], $resolver->requested);
    }

    public function testClosureAndObjectHandlersNeverTouchTheResolver(): void
    {
        $resolver = new class implements HandlerResolver {
            #[\Override]
            public function resolve(string $id): object
            {
                throw new LogicException('must not resolve');
            }
        };
        $closure = static fn(): null => null;

        self::assertSame($closure, new LazyHandler($closure)->resolve($resolver));
    }

    public function testDefaultResolverBuildsTheClassThroughTheObjectFactory(): void
    {
        $logger = new NullLogger();
        $resolver = new ObjectFactoryHandlerResolver(new ConstructorObjectFactory([LoggerInterface::class => $logger]));

        $handler = $resolver->resolve(GreetingHandler::class);

        self::assertInstanceOf(GreetingHandler::class, $handler);
        self::assertSame($logger, $handler->logger);
    }

    public function testDefaultResolverReportsAnUnknownIdentifier(): void
    {
        $resolver = new ObjectFactoryHandlerResolver(new ConstructorObjectFactory());

        $this->expectException(ObjectCreationFailed::class);

        $resolver->resolve('not.a.class');
    }
}
