<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\TransferStats;

/**
 * Whether any byte of a request left this process, over all attempts of one call: its retries, and the ones cURL makes
 * by itself when a reused connection turns out to be closed. The exception of the last attempt cannot tell.
 *
 * @internal
 */
final class Transmission
{
    private bool $attempted = false;

    private bool $maybeSent = false;

    public function record(TransferStats $stats): void
    {
        $this->attempted = true;
        // Only cURL counts what it sent; without a count the request may have been sent
        $this->maybeSent = $this->maybeSent || $stats->getHandlerStat('request_size') !== 0;
    }

    public function certainlyNotSent(): bool
    {
        return $this->attempted && !$this->maybeSent;
    }
}
