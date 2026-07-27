<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

abstract class KeyResponse
{
    public const int SUCCESS = 200;
    public const int KEY_NOT_FOUND = 204;
    public const int ACTOR_NOT_FOUND = 400;
}
