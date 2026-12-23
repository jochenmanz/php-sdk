<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Psr\Log\AbstractLogger;

final class TopicLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    public function errors(): array
    {
        return array_values(array_filter($this->records, static fn(array $r): bool => $r[0] === 'error'));
    }
}
