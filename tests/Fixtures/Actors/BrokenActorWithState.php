<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Actor;

class BrokenActorWithState extends AbstractActor implements Actor
{
    public function __construct(protected string $id, private BrokenActorState $state)
    {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'BrokenState';
    }

    function getId(): string
    {
        return $this->id;
    }
}
