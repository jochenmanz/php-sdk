<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\Actors\Timer;
use DateInterval;

final class HostedAliasActor extends AbstractActor implements HostedAliasActorApi
{
    public static bool $timerOnActivation = false;
    public static bool $writeOnDeactivation = false;
    public static int $activations = 0;
    public static int $deactivations = 0;

    public static ?Closure $whileActivating = null;

    public static ?Closure $whileDeactivating = null;

    public static ?Closure $betweenTimers = null;

    public static ?Closure $whileNaming = null;

    public function __construct(
        string $id,
        private HostedAliasState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        if (self::$whileNaming !== null) {
            (self::$whileNaming)();
        }

        return 'HostedDeclared';
    }

    #[\Override]
    public function onActivation(): void
    {
        ++self::$activations;
        if (self::$timerOnActivation) {
            $this->createTimer(new Timer('tick', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        }
        if (self::$whileActivating !== null) {
            (self::$whileActivating)($this);
        }
    }

    #[\Override]
    public function onDeactivation(): void
    {
        ++self::$deactivations;
        if (self::$writeOnDeactivation) {
            $this->state->value = 'goodbye';
        }
        if (self::$whileDeactivating !== null) {
            (self::$whileDeactivating)();
        }
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
    }

    public function timers(): void
    {
        $this->createTimer(new Timer('before', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        $nested = self::$betweenTimers;
        self::$betweenTimers = null;
        if ($nested !== null) {
            $nested();
        }
        $this->createTimer(new Timer('after', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
    }
}
