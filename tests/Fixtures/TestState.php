<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

use Dapr\Consistency\Consistency;
use Dapr\State\Attributes\StateStore;
use Dapr\State\TransactionalState;

#[StateStore('store', Consistency::EventualLastWrite)]
class TestState extends TransactionalState
{
    public string $with_initial = "initial";
    public ?string $without_initial = null;
    public ?TestObj $complex = null;

    public function setSomething()
    {
        $this->without_initial = 'something';
    }
}
