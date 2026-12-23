<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;

/**
 * The histories that the sidecar has sent over one connection. Later turns of the same instance bring only the events
 * since then.
 *
 * It may forget any of them: a history that is missing or does not fit is read from the sidecar again.
 *
 * @internal
 */
final class HistoryCache
{
    private const string GET_HISTORY = '/TaskHubSidecarService/GetInstanceHistory';

    /** @var array<array-key, PastEvents> by instance ID, the least recently used first */
    private array $histories = [];

    private int $bytes = 0;

    /**
     * @param int $limit bytes of messages to keep. Their events take up to 14 times as much memory. The history in use stays
     *        even if it is larger, or it would be read again on every turn.
     */
    public function __construct(
        private readonly Channel $channel,
        private readonly int $limit = 4 << 20,
    ) {}

    /**
     * The whole history before this turn.
     *
     * @param array{instanceId: string, pastEvents: list<array<string, mixed>>, cachedHistory?: array{eventCount: int}, ...} $request
     * @param int $bytes size of the work item
     *
     * @throws DispatchFailure when a missing history cannot be read; the next connection starts with whole histories
     */
    public function complete(array $request, int $bytes): PastEvents
    {
        $id = $request['instanceId'];
        $expected = $request['cachedHistory']['eventCount'] ?? null;
        $known = $this->histories[$id] ?? null;
        $past = match (true) {
            $expected === null => PastEvents::of($request['pastEvents'], $bytes),
            $known !== null && count($known->events) === $expected => $known->followedBy(
                $request['pastEvents'],
                $bytes,
            ),
            default => $this->read($id),
        };
        $this->remember($id, $past);

        return $past;
    }

    private function remember(string $id, PastEvents $past): void
    {
        $this->forget($id);
        $this->histories[$id] = $past;
        $this->bytes += $past->bytes;
        while ($this->bytes > $this->limit && count($this->histories) > 1) {
            $this->forget((string) array_key_first($this->histories));
        }
    }

    private function forget(string $id): void
    {
        $this->bytes -= ($this->histories[$id] ?? null)?->bytes ?? 0;
        unset($this->histories[$id]);
    }

    private function read(string $id): PastEvents
    {
        try {
            $response = $this->channel->send(self::GET_HISTORY, Channel::encode(self::GET_HISTORY, [
                'instanceId' => $id,
            ]));
            /** @var array{events: list<array<string, mixed>>} $history */
            $history = Channel::decode(self::GET_HISTORY, $response);
        } catch (DaprException $failure) {
            throw new DispatchFailure($failure, permanent: false);
        }

        return PastEvents::of($history['events'], strlen($response));
    }
}
