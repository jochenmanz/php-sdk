<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Bridge\Laravel\Internal\LaravelObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Dapr\Tests\Fixtures\ClockService;
use Dapr\Tests\Fixtures\FixedClock;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\TestCase;

class LaravelObjectFactoryTest extends TestCase
{
    public function testDependenciesComeFromTheContainerAndArgumentsFromTheCaller(): void
    {
        $clock = new FixedClock();
        $container = new Container();
        $container->instance(ClockService::class, $clock);

        $widget = new LaravelObjectFactory($container)->make(ClockedWidget::class, ['id' => 'a-1', 'suffix' => 'custom']);

        self::assertSame(['a-1', 'custom', $clock], [$widget->id, $widget->suffix, $widget->clock]);
    }

    public function testBindingResolutionFailureBecomesObjectCreationFailed(): void
    {
        $factory = new LaravelObjectFactory(new Container());

        try {
            $factory->make(ClockedWidget::class, ['id' => 'a-1']);
            self::fail('An unbound interface must be rejected');
        } catch (ObjectCreationFailed $exception) {
            self::assertInstanceOf(BindingResolutionException::class, $exception->getPrevious());
        }
    }
}
