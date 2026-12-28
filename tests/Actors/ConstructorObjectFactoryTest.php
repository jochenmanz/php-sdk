<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Dapr\Tests\Fixtures\ClockService;
use Dapr\Tests\Fixtures\FixedClock;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function testAParameterWithADefaultDoesNotKeepTheNextOnesFromTheirServices(): void
    {
        $clock = new FixedClock();
        $object = new class($clock) {
            public function __construct(
                public readonly ClockService $clock,
                public readonly string|int $size = 3,
                public readonly ?ClockService $second = null,
            ) {}
        };

        $made = new ConstructorObjectFactory([ClockService::class => $clock])->make($object::class, []);

        self::assertSame([$clock, 3, $clock], [$made->clock, $made->size, $made->second]);
    }

    #[TestWith(['Dapr\Missing', 'does not exist'])]
    #[TestWith([ClockService::class, 'does not exist'])]
    #[TestWith([\Dapr\Actors\Actor::class, 'is not instantiable'])]
    public function testAClassThatCannotBeCreatedIsReported(string $class, string $reason): void
    {
        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage($reason);

        new ConstructorObjectFactory()->make($class, []);
    }

    public function testMissingDependencyIsReportedByParameterName(): void
    {
        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$clock');

        new ConstructorObjectFactory()->make(ClockedWidget::class, ['id' => 'a-1']);
    }
}
