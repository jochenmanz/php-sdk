<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Bridge\Laravel\Internal\LaravelObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\ClockedWidget;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\TestCase;

class LaravelObjectFactoryTest extends TestCase
{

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
