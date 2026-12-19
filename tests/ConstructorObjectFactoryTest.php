<?php

declare(strict_types=1);

use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use PHPUnit\Framework\TestCase;

interface ClockService
{
    public function now(): string;
}

final class FixedClock implements ClockService
{
    #[\Override]
    public function now(): string
    {
        return '2026-01-01';
    }
}

final class ClockedWidget
{
    public function __construct(
        public readonly string $id,
        public readonly ClockService $clock,
        public readonly string $suffix = 'default',
    ) {}
}

final class NullableDependencyWidget
{
    public function __construct(
        public readonly ?ClockService $clock = null,
    ) {}
}

abstract class AbstractWidget {}

class ConstructorObjectFactoryTest extends TestCase
{
    public function testBuildsObjectWithoutConstructor(): void
    {
        self::assertInstanceOf(FixedClock::class, new ConstructorObjectFactory()->make(FixedClock::class));
    }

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

    public function testParametersThatTheConstructorDoesNotDeclareAreIgnored(): void
    {
        $widget = new ConstructorObjectFactory()->make(NullableDependencyWidget::class, ['id' => 'ignored']);

        self::assertNull($widget->clock);
    }

    public function testMissingDependencyIsReportedByParameterName(): void
    {
        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$clock');

        new ConstructorObjectFactory()->make(ClockedWidget::class, ['id' => 'a-1']);
    }

    public function testUnknownAndNonInstantiableClassesAreRejected(): void
    {
        $factory = new ConstructorObjectFactory();

        try {
            $factory->make('Does\\Not\\Exist');
            self::fail('An unknown class must be rejected');
        } catch (ObjectCreationFailed $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        }

        $this->expectException(ObjectCreationFailed::class);
        $factory->make(AbstractWidget::class);
    }
}
