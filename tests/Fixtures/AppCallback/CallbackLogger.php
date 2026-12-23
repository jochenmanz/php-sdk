<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Psr\Log\AbstractLogger;

final class CallbackLogger extends AbstractLogger
{
    /** @var list<array{string, string}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message];
    }

    public function errorCount(): int
    {
        return count(array_filter($this->records, static fn(array $r): bool => $r[0] === 'error'));
    }
}
