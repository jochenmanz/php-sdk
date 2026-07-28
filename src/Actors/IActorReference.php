<?php

declare(strict_types=1);

namespace Dapr\Actors;

interface IActorReference
{
    public static function get(mixed $actor): IActorReference;

    public function getActorId(): string;

    public function getActorType(): string;
}
