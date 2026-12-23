<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\ActorTrait;

/**
 * Uses `ActorTrait` and declares a property with a name the SDK previously used inside the trait, with a different
 * type. The trait no longer declares that property, so the class composes. Kept in its own file so a trait declaring
 * the property only breaks loading for the test that uses this class.
 */
#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedPropertyNameActorApi
{
    public function own(): array;
}
