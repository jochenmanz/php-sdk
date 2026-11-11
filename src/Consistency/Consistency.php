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

    // @infection-ignore-all — tested indirectly via state HTTP body assertions
    public function consistency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::EventualLastWrite => 'eventual',
            self::StrongFirstWrite, self::StrongLastWrite => 'strong',
        };
    }

    // @infection-ignore-all — tested indirectly via state HTTP body assertions
    public function concurrency(): string
    {
        return match ($this) {
            self::EventualFirstWrite, self::StrongFirstWrite => 'first-write',
            self::EventualLastWrite, self::StrongLastWrite => 'last-write',
        };
    }
}
