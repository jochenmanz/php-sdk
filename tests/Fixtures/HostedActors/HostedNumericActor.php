<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Closure;
use Dapr\Actors\AbstractActor;

final class HostedNumericActor extends AbstractActor implements HostedNumericActorApi
{
    private static int $instances = 0;

    private int $instance;

    public function __construct(
        string $id,
        private HostedAliasState $state,
    ) {
        parent::__construct($id);
        $this->instance = ++self::$instances;
    }

    #[\Override]
    public function getType(): string
    {
        return 'Numbered';
    }

    #[\Override]
    public function getId(): mixed
    {
        return (int) $this->id;
    }

    /** @var list<string> */
    public static array $activatedIds = [];

    #[\Override]
    public function onActivation(): void
    {
        self::$activatedIds[] = $this->getActorReference()->getActorId();
    }

    /** @var list<string> */
    public static array $deactivatedIds = [];

    #[\Override]
    public function onDeactivation(): void
    {
        self::$deactivatedIds[] = $this->getActorReference()->getActorId();
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
    }

    public function instance(): int
    {
        return $this->instance;
    }

    public static ?Closure $inTurn = null;

    public function reenter(): void
    {
        if (self::$inTurn !== null) {
            (self::$inTurn)();
        }
    }
}
