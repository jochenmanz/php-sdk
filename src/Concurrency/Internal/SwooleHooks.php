<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * @internal
 */
final class SwooleHooks
{
    private function __construct() {}

    /**
     * Swoole can replace PHP's cURL functions by its own, which end the process when they get the SDK's requests.
     *
     * @throws \LogicException when it does so
     */
    public static function refuse(): void
    {
        if (!extension_loaded('swoole')) {
            return;
        }
        $curl = 0;
        foreach (['SWOOLE_HOOK_CURL', 'SWOOLE_HOOK_NATIVE_CURL'] as $hook) {
            $curl |= defined($hook) ? (int) constant($hook) : 0;
        }
        if ((\Swoole\Runtime::getHookFlags() & $curl) !== 0) {
            throw new \LogicException(
                "The Dapr SDK does not work with Swoole's cURL hooks. Leave SWOOLE_HOOK_CURL and "
                . 'SWOOLE_HOOK_NATIVE_CURL out of hook_flags.',
            );
        }
    }
}
