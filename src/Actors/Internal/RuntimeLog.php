<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\NotFound;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * The runtime's diagnostics. A throwing logger never alters ownership, cleanup, or HTTP status codes.
 *
 * @internal
 */
final readonly class RuntimeLog
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) { // @mago-expect lint:no-empty-catch-clause — diagnostic logging must never replace outcomes
            // A logger failure has nowhere else to go: logging it would call the same logger.
        }
    }

    public function notLocated(\Throwable $cause, ActorReference $reference): NotFound
    {
        $this->log(LogLevel::CRITICAL, 'Failed to resolve actor {type}/{id}: {message}', [
            'type' => $reference->actorType,
            'id' => $reference->id,
            'message' => $cause->getMessage(),
            'exception' => $cause,
        ]);

        return new NotFound('Actor could not be located', previous: $cause);
    }

    public function keptWhileDeactivating(ActorReference $reference): void
    {
        $this->log(
            LogLevel::WARNING,
            'Deactivating actor {type}/{id} outside its active activation; that activation is kept',
            ['type' => $reference->actorType, 'id' => $reference->id],
        );
    }
}
