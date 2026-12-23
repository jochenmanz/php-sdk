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
    private bool $attempted = false;

    private bool $maybeSent = false;

    private bool $repetitionRefused = false;

    public function record(TransferStats $stats): void
    {
        $this->attempted = true;
        // Only cURL reports request_size; without it, assume the request may have been sent.
        $this->maybeSent = $this->maybeSent || $stats->getHandlerStat('request_size') !== 0;
        $this->repetitionRefused = $stats->getHandlerErrorData() === \CURLE_ABORTED_BY_CALLBACK;
    }

    /**
     * Whether cURL lost the connection after it had sent the request, and {@see CurlTicker} kept it from sending it again.
     */
    public function isRepetitionRefused(): bool
    {
        return $this->repetitionRefused;
    }

    public function certainlyNotSent(): bool
    {
        return $this->attempted && !$this->maybeSent;
    }
}
