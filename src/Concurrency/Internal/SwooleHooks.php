<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * Swoole's hooks replace functions of PHP by its own, most of which suspend the coroutine. In a fiber this can crash PHP.
 *
 * Switching them off around a fiber is not enough: a socket that was opened before stays hooked.
 *
 * @internal
 */
final class SwooleHooks
{
    private function __construct() {}

    /**
     * Before app code runs in a fiber.
     *
     * @throws \LogicException while a hook is on
     */
    public static function refuseAll(): void
    {
        self::refuse(~0);
    }

    /**
     * Before every request: the hooked cURL functions end the process when they get the SDK's requests, also outside of a fiber.
     *
     * @throws \LogicException while a cURL hook is on
     */
    public static function refuseCurl(): void
    {
        $curl = 0;
        foreach (['SWOOLE_HOOK_CURL', 'SWOOLE_HOOK_NATIVE_CURL'] as $hook) {
            $curl |= defined($hook) ? (int) constant($hook) : 0;
        }
        self::refuse($curl);
    }

    private static function refuse(int $hooks): void
    {
        if (extension_loaded('swoole') && (\Swoole\Runtime::getHookFlags() & $hooks) !== 0) {
            throw new \LogicException(
                "Swoole's hooks are on, and they can crash PHP in the Dapr SDK. Switch them off: set 'hook_flags' => 0 in the "
                . "settings of the Swoole server, or call Swoole\\Coroutine::set(['hook_flags' => 0]) before the first coroutine.",
            );
        }
    }
}
