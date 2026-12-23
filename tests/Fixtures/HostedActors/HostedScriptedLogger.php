<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Closure;

final class HostedScriptedLogger extends \Psr\Log\AbstractLogger
{
    /** @var array<string, Closure> */
    public array $next = [];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        $action = $this->next[$level] ?? null;
        unset($this->next[$level]);
        if ($action !== null) {
            $action();
        }
    }
}
