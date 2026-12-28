<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\Bridge\PhpDi\PhpDiObjectFactory;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Dapr\Tests\Fixtures\ClockService;
use Dapr\Tests\Fixtures\FixedClock;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

class ObjectFactoryAdapterTest extends TestCase
{
    public function testPsr11FactoryWrapsContainerFailures(): void
    {
        $failure = new class('boom') extends RuntimeException implements ContainerExceptionInterface {};
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willThrowException($failure);
        $factory = new Psr11ObjectFactory($container);

        try {
            $factory->make(ClockedWidget::class, ['id' => 'a-1']);
            self::fail('A failing container must surface as ObjectCreationFailed');
        } catch (ObjectCreationFailed $exception) {
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testPhpDiFactoryAutowiresServicesAndPassesRuntimeArguments(): void
    {
        $container = new ContainerBuilder()->addDefinitions([ClockService::class => \DI\create(FixedClock::class)])->build();
        $factory = new PhpDiObjectFactory($container);

        $widget = $factory->make(ClockedWidget::class, ['id' => 'a-1', 'suffix' => 'custom']);

        self::assertSame('a-1', $widget->id);
        self::assertSame('custom', $widget->suffix);
        self::assertSame('2026-01-01', $widget->clock->now());
    }

    public function testPhpDiFactoryMapsContainerErrorsToObjectCreationFailed(): void
    {
        $factory = new PhpDiObjectFactory(new ContainerBuilder()->build());

        try {
            $factory->make(ClockedWidget::class, ['id' => 'a-1']);
            self::fail('An unresolvable dependency must be rejected');
        } catch (ObjectCreationFailed $exception) {
            self::assertInstanceOf(ContainerExceptionInterface::class, $exception->getPrevious());
        }
    }
}
