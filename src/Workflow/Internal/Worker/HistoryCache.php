<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Grpc\Internal\Channel;

/**
 * The histories that the sidecar has sent over one connection. Later turns of the same run bring only the events since then.
 *
 * It may forget any of them: a history that is missing or does not fit is read from the sidecar again.
 *
 * @internal
 */
final class HistoryCache
{
    private const string GET_HISTORY = '/TaskHubSidecarService/GetInstanceHistory';

    /** @var array<array-key, array{run: string, past: PastEvents}> by instance ID, the least recently used first */
    private array $histories = [];

    private int $bytes = 0;

    /**
     * @param int $limit bytes of memory for the events. The history in use stays even if it is larger, or it would be read
     *                   again on every turn.
     */
    public function __construct(
        private readonly Channel $channel,
        private readonly int $limit = 32 << 20,
    ) {}

    /**
     * The whole history before this turn.
     *
     * The sidecar counts events per instance ID. It does not notice that the instance has started again elsewhere, and so has
     * another history. The execution ID tells, except for a rerun, which has the ID of the instance it repeats. So nothing is
     * kept of a rerun.
     *
     * @param array{
     *     instanceId: string,
     *     executionId?: array{value: string},
     *     pastEvents: list<array<string, mixed>>,
     *     cachedHistory?: array{eventCount: int},
     *     ...
     * } $request
     *
     * @throws DispatchFailure when a missing history cannot be read; the next connection starts with whole histories
     */
    public function complete(array $request): PastEvents
    {
        $id = $request['instanceId'];
        $run = $request['executionId']['value'] ?? '';
        $expected = $request['cachedHistory']['eventCount'] ?? null;
        $known = $this->histories[$id] ?? null;
        $past = match (true) {
            $expected === null => PastEvents::of($request['pastEvents']),
            $known !== null && $known['run'] === $run && count($known['past']->events) === $expected
                => $known['past']->followedBy($request['pastEvents']),
            default => $this->read($id, $expected),
        };
        $this->forget($id);
        if ($past->isRerun) {
            return $past;
        }
        $this->histories[$id] = ['run' => $run, 'past' => $past];
        $this->bytes += $past->bytes;
        while ($this->bytes > $this->limit && count($this->histories) > 1) {
            $this->forget((string) array_key_first($this->histories));
        }

        return $past;
    }

    /**
     * To be called when a run has ended. The instance may start again with another history.
     */
    public function forget(string $id): void
    {
        $this->bytes -= ($this->histories[$id] ?? null)['past']->bytes ?? 0;
        unset($this->histories[$id]);
    }

    private function read(string $id, int $expected): PastEvents
    {
        try {
            /** @var array{events: list<array<string, mixed>>} $history */
            $history = $this->channel->unary(self::GET_HISTORY, ['instanceId' => $id]);
            if (count($history['events']) < $expected) {
                throw new MalformedResponse("The sidecar returned an incomplete history of the workflow '{$id}'");
            }
        } catch (DaprException $failure) {
            throw new DispatchFailure($failure, permanent: false);
        }

        return PastEvents::of($history['events']);
    }
}
