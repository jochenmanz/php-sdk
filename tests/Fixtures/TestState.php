<?php

namespace Fixtures;

use Dapr\Consistency\EventualLastWrite;
use Dapr\State\Attributes\StateStore;
use Dapr\State\TransactionalState;
use Psr\Container\ContainerInterface;

#[StateStore('store', EventualLastWrite::class)]
class TestState extends TransactionalState
{
    public string $with_initial = "initial";
    public ?string $without_initial = null;
    public ?TestObj $complex = null;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);
    }

    public function setSomething()
    {
        $this->without_initial = 'something';
    }
}
