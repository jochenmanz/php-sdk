<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use InvalidArgumentException;

/**
 * When a worker has to stop by itself, so that its supervisor starts a fresh process. It finishes its work first, as after a
 * stop signal, while PHP's own `memory_limit` would end the process in the middle of it.
 *
 * @internal
 */
final readonly class WorkerLimits
{
    /**
     * @param int $seconds 0 for no limit
     * @param int $bytes of memory, 0 for no limit
     */
    private function __construct(
        private int $seconds,
        private int $bytes,
    ) {}

    /**
     * @param mixed $seconds option of a command; null or 0 for no limit
     * @param mixed $memory option of a command: bytes, or a number with K, M or G; null or 0 for no limit
     *
     * @throws InvalidArgumentException when one of them is something else, or the process uses more memory already
     */
    public static function of(mixed $seconds, mixed $memory): self
    {
        $time = filter_var($seconds ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_int($time)) {
            throw new InvalidArgumentException('The time limit must be a number of seconds');
        }
        $size = is_scalar($memory ?? 0) ? (string) ($memory ?? 0) : '';
        if (preg_match('/^\d+[KMG]?$/iD', $size) !== 1) {
            throw new InvalidArgumentException('The memory limit must be a number, for example 128M');
        }

        $bytes = ini_parse_quantity($size);
        $used = memory_get_usage(true);
        if ($bytes > 0 && $used >= $bytes) {
            throw new InvalidArgumentException(
                "The app needs {$used} bytes before the worker has done anything, so with a memory limit of {$size} it would never work",
            );
        }

        return new self($time, $bytes);
    }

    /**
     * Same as {@see of()}, but with the memory as a number of megabytes.
     *
     * @throws InvalidArgumentException when one of them is something else, or the process uses more memory already
     */
    public static function inMegabytes(mixed $seconds, mixed $megabytes): self
    {
        $size = filter_var($megabytes ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($size)
            ? self::of($seconds, "{$size}M")
            : throw new InvalidArgumentException('The memory limit must be a number of megabytes, without a unit');
    }

    /**
     * @param float $seconds that the worker has run
     *
     * @return ?string the limit that is reached
     */
    public function reachedAfter(float $seconds): ?string
    {
        return match (true) {
            $this->seconds > 0 && $seconds >= $this->seconds => "time limit of {$this->seconds} seconds",
            $this->bytes > 0 && memory_get_usage(true) >= $this->bytes => "memory limit of {$this->bytes} bytes",
            default => null,
        };
    }
}
