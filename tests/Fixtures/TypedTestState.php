<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

use Dapr\Consistency\Consistency;
use Dapr\State\Attributes\StateStore;
use Dapr\State\TransactionalState;

#[StateStore('store', Consistency::EventualLastWrite)]
class TypedTestState extends TransactionalState
{
    public int $count = 0;
    public bool $flag = false;
    public ?string $optional = 'old';
    public array $items = [];
    public ?TestObj $obj = null;
}
