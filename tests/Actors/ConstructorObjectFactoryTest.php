<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Dapr\Tests\Fixtures\ClockService;
use Dapr\Tests\Fixtures\FixedClock;
use PHPUnit\Framework\TestCase;

class ConstructorObjectFactoryTest extends TestCase
{
    public function testExplicitParametersAndRegisteredServicesFillTheConstructor(): void
    {
        $clock = new FixedClock();
        $factory = new ConstructorObjectFactory([ClockService::class => $clock]);

        $widget = $factory->make(ClockedWidget::class, ['id' => 'a-1']);

        self::assertSame('a-1', $widget->id);
        self::assertSame($clock, $widget->clock);
        self::assertSame('default', $widget->suffix);
    }

    public function testExplicitParameterWinsOverRegisteredService(): void
    {
        $registered = new FixedClock();
        $explicit = new FixedClock();
        $factory = new ConstructorObjectFactory([ClockService::class => $registered]);

        $widget = $factory->make(ClockedWidget::class, ['id' => 'a-1', 'clock' => $explicit, 'suffix' => 'custom']);

        self::assertSame($explicit, $widget->clock);
        self::assertSame('custom', $widget->suffix);
    }

    public function testMissingDependencyIsReportedByParameterName(): void
    {
        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$clock');

        new ConstructorObjectFactory()->make(ClockedWidget::class, ['id' => 'a-1']);
    }
}
