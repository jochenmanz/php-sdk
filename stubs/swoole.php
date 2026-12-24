<?php

/**
 * Signatures of the optional `ext-swoole` API that the SDK calls.
 *
 * Only `mago analyze` reads this file (it is listed under `[source] includes` in mago.toml): the extension is not
 * installed when CI analyzes the code, and there is no Composer stub package for it. It is not autoloaded.
 */

namespace Swoole;

class Timer
{
    public static function tick(int $msec, callable $callback, mixed ...$args): int|false {}

    public static function clear(int $timerId): bool {}
}

class Coroutine
{
    public static function getCid(): int {}
}

class Process
{
    public static function kill(int $pid, int $signal = 15): bool {}
}

class Runtime
{
    public static function getHookFlags(): int {}
}

namespace Swoole\Coroutine;

class Channel
{
    public function __construct(int $capacity = 1) {}

    public function push(mixed $data): bool {}

    public function pop(float $timeout = -1): mixed {}
}
