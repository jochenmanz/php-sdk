<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Client\Handlers\Internal\HistoryEvents;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Workflow\PropagatedHistory;

/**
 * Reads the `PropagatedHistory` message of a work item. The sidecar has already verified its signatures.
 *
 * @phpstan-type PropagatedChunk array{rawEvents: list<string>, appId: string, instanceId: string, workflowName: string, ...}
 *
 * @internal
 */
final class PropagatedHistories
{
    private function __construct() {}

    /**
     * @param array{chunks: list<PropagatedChunk>, ...}|null $message
     *
     * @return list<PropagatedHistory> one per workflow, the caller last
     *
     * @throws MalformedMessage when an event cannot be decoded
     */
    public static function fromMessage(?array $message): array
    {
        $codec = new Codec();

        return array_map(
            static fn(array $chunk): PropagatedHistory => new PropagatedHistory(
                $chunk['appId'],
                $chunk['instanceId'],
                $chunk['workflowName'],
                array_map(static fn(string $event) => HistoryEvents::fromMessage($codec->decode(
                    'HistoryEvent',
                    $event,
                )), $chunk['rawEvents']),
            ),
            $message['chunks'] ?? [],
        );
    }
}
