<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * Tracks context carriers whose state propagates to child tasks. Carriers are held weakly so collected services drop out.
 *
 * @internal
 */
final class ContextRegistry
{
    /** @var \WeakMap<ContextCarrier<mixed>, true>|null */
    private static ?\WeakMap $carriers = null;

    private function __construct() {}

    /**
     * @param ContextCarrier<mixed> $carrier
     */
    public static function register(ContextCarrier $carrier): void
    {
        self::$carriers ??= new \WeakMap();
        self::$carriers[$carrier] = true;
    }

    /**
     * @return list<ContextCarrier<mixed>>
     */
    public static function carriers(): array
    {
        $carriers = [];
        foreach (self::$carriers ?? [] as $carrier => $_) {
            $carriers[] = $carrier;
        }

        return $carriers;
    }
}
