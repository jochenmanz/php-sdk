<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Symfony\Component\Lock\Key;

/**
 * The lease slots of Symfony keys whose acquisition waits for the sidecar. The lock call suspends the calling task and
 * another may then act on the same key: it must not start a second acquisition, or mistake the key for unheld and
 * report a release that the acquisition then undoes.
 *
 * The record is process-wide because it belongs to the key and the slot, not to a store: two stores with the same
 * configuration share the slot on the key, so one must see what the other has pending.
 *
 * @internal
 */
final class PendingAcquisitions
{
    /** @var \WeakMap<Key, list<string>>|null the pending slots by key */
    private static ?\WeakMap $pending = null;

    private function __construct() {}

    public static function isPending(Key $key, string $slot): bool
    {
        return in_array($slot, self::slots($key), true);
    }

    public static function begin(Key $key, string $slot): void
    {
        self::$pending ??= new \WeakMap();
        self::$pending[$key] = [...self::slots($key), $slot];
    }

    public static function end(Key $key, string $slot): void
    {
        $remaining = array_values(array_diff(self::slots($key), [$slot]));
        if ($remaining === []) {
            self::$pending?->offsetUnset($key);

            return;
        }
        self::$pending ??= new \WeakMap();
        self::$pending[$key] = $remaining;
    }

    /**
     * @return list<string>
     */
    private static function slots(Key $key): array
    {
        return self::$pending !== null && self::$pending->offsetExists($key) ? self::$pending[$key] : [];
    }
}
