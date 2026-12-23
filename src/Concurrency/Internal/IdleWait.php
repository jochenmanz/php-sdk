<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * What the scheduler does while no task can go on: it sleeps until an answer arrives or a delay is over.
 *
 * @internal
 */
final class IdleWait
{
    /** Seconds until tickers that only watch something else, such as stop signals, have their turn again. */
    private const float LONGEST = 0.02;

    /** Pace in microseconds for a ticker that cannot wait on its own. */
    private const int POLL_INTERVAL = 300;

    /**
     * PHP cannot wait for several connections of different kinds at once. While it waits for one of them, the others are
     * looked at after this time, which doubles for as long as nothing happens.
     */
    private const float SHORTEST_TURN = 0.000_05;
    private const float LONGEST_TURN = 0.001;

    private float $turn = self::SHORTEST_TURN;

    /** A task has gone on, so the next answer may be close. */
    public function reset(): void
    {
        $this->turn = self::SHORTEST_TURN;
    }

    /**
     * @param iterable<Ticker, true> $tickers all but the delays
     */
    public function wait(iterable $tickers, float $untilNextDelay): void
    {
        $networks = [];
        foreach ($tickers as $ticker => $_) {
            if ($ticker->inFlight() === 0) {
                continue;
            }
            if (!$ticker instanceof NetworkTicker) {
                usleep(self::POLL_INTERVAL);

                return;
            }
            $networks[] = $ticker;
        }
        $seconds = min($untilNextDelay, self::LONGEST);
        if ($networks === []) {
            usleep($untilNextDelay === INF ? self::POLL_INTERVAL : max(0, (int) ceil($seconds * 1e6)));
        } elseif (count($networks) === 1) {
            $networks[0]->wait($seconds);
        } else {
            $networks[0]->wait(min($seconds, $this->turn));
            $this->turn = min(2 * $this->turn, self::LONGEST_TURN);
        }
    }
}
