<?php

declare(strict_types=1);

namespace Dapr\Consistency;

enum Consistency: string
{
    case EventualFirstWrite = 'eventual-first-write';
    case EventualLastWrite = 'eventual-last-write';
    case StrongFirstWrite = 'strong-first-write';
    case StrongLastWrite = 'strong-last-write';

    public function isFirstWrite(): bool
    {
        return $this === self::EventualFirstWrite || $this === self::StrongFirstWrite;
    }

    /**
     * The same consistency level with `first-write` concurrency. A write that carries an ETag needs it, whatever the
     * caller asked for: the store ignores the ETag of a `last-write`.
     */
    public function withFirstWrite(): self
    {
        return match ($this) {
            self::EventualFirstWrite, self::EventualLastWrite => self::EventualFirstWrite,
            self::StrongFirstWrite, self::StrongLastWrite => self::StrongFirstWrite,
        };
    }

    public function consistency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::EventualLastWrite => 'eventual',
            self::StrongFirstWrite, self::StrongLastWrite => 'strong',
        };
    }

    public function concurrency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::StrongFirstWrite => 'first-write',
            self::EventualLastWrite, self::StrongLastWrite => 'last-write',
        };
    }
}
