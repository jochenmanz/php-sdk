<?php

namespace Fixtures;

use Dapr\Consistency\EventualLastWrite;
use Dapr\State\Attributes\StateStore;
use Dapr\State\TransactionalState;
use DI\FactoryInterface;
use Psr\Container\ContainerInterface;

#[StateStore('store', EventualLastWrite::class)]
class TypedTestState extends TransactionalState
{
    public int $count = 0;
    public bool $flag = false;
    public array $items = [];
    public ?TestObj $obj = null;

    public function __construct(ContainerInterface $container, FactoryInterface $factory)
    {
        parent::__construct($container, $factory);
    }
}
