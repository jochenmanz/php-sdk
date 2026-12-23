<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;

final class HostedRecordingRuntime extends ActorRuntime
{
    /** @var list<array{string, ?string}> */
    public array $deactivations = [];

    public ?Closure $beforeDeactivating = null;

    public ?Closure $beforeResolving = null;

    #[\Override]
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $before = $this->beforeResolving;
        $this->beforeResolving = null;
        if ($before !== null) {
            $before($reference);
        }

        return parent::resolveActor($reference, $loan);
    }

    #[\Override]
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        if ($this->beforeDeactivating !== null) {
            ($this->beforeDeactivating)();
        }
        $this->deactivations[] = [(string) $actor->getId(), $actorType];
        parent::deactivateActor($actor, $actorType);
    }
}
