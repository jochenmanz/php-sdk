<?php

declare(strict_types=1);

namespace Dapr\Consistency;

enum Consistency: string
{
    case EventualFirstWrite = 'eventual-first-write';
    case EventualLastWrite = 'eventual-last-write';
    case StrongFirstWrite = 'strong-first-write';
    case StrongLastWrite = 'strong-last-write';

    /** @internal */
    public function isFirstWrite(): bool
    {
        return $this === self::EventualFirstWrite || $this === self::StrongFirstWrite;
    }

    /**
     * Returns this consistency level with `first-write` concurrency. Writes carrying an ETag require `first-write`
     * regardless of the requested concurrency, because the store ignores ETags under `last-write`.
     *
     * @internal
     */
    public function withFirstWrite(): self
    {
        return match ($this) {
            self::EventualFirstWrite, self::EventualLastWrite => self::EventualFirstWrite,
            self::StrongFirstWrite, self::StrongLastWrite => self::StrongFirstWrite,
        };
    }

    /** @internal */
    public function consistency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::EventualLastWrite => 'eventual',
            self::StrongFirstWrite, self::StrongLastWrite => 'strong',
        };
    }

    /** @internal */
    public function concurrency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::StrongFirstWrite => 'first-write',
            self::EventualLastWrite, self::StrongLastWrite => 'last-write',
        };
    }
}
