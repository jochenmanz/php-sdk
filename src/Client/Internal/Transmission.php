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
    /** `CURLE_ABORTED_BY_CALLBACK`, which PHP defines only with `ext-curl`. */
    private const int ABORTED_BY_CALLBACK = 42;

    private TransmissionPhase $phase = TransmissionPhase::Unknown;

    public function record(TransferStats $stats): void
    {
        // Only cURL reports request_size; without it, assume the request may have been sent.
        $isSent =
            $this->phase === TransmissionPhase::MaybeSent
            || $this->phase === TransmissionPhase::RepetitionRefused
            || $stats->getHandlerStat('request_size') !== 0;
        $this->phase = match (true) {
            $stats->getHandlerErrorData() === self::ABORTED_BY_CALLBACK => TransmissionPhase::RepetitionRefused,
            $isSent => TransmissionPhase::MaybeSent,
            default => TransmissionPhase::NotSent,
        };
    }

    /**
     * Whether cURL lost the connection after it had sent the request, and {@see CurlTicker} kept it from sending it again.
     */
    public function isRepetitionRefused(): bool
    {
        return $this->phase === TransmissionPhase::RepetitionRefused;
    }

    public function certainlyNotSent(): bool
    {
        return $this->phase === TransmissionPhase::NotSent;
    }
}
