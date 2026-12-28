<?php

declare(strict_types=1);

namespace App\Actors;

use Dapr\Actors\Attributes\ActorInterface;

/** What other apps can call, whatever language they are written in. */
#[ActorInterface]
interface SensorInterface
{
    public function report(Reading $reading): Summary;

    public function summary(): Summary;
}
