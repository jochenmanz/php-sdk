<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\TransferStats;

/**
 * Tracks whether any byte of a request left the process across all attempts (explicit retries plus cURL's automatic
 * retry on stale pooled connections). The final attempt's exception alone cannot prove nothing was sent.
 *
 * @internal
 */
final class Transmission
{
    private TransmissionPhase $phase = TransmissionPhase::Unknown;

    public function record(TransferStats $stats): void
    {
        // Only cURL reports request_size; without it, assume the request may have been sent.
        $this->phase =
            $this->phase === TransmissionPhase::MaybeSent || $stats->getHandlerStat('request_size') !== 0
                ? TransmissionPhase::MaybeSent
                : TransmissionPhase::NotSent;
    }

    public function certainlyNotSent(): bool
    {
        return $this->phase === TransmissionPhase::NotSent;
    }
}
