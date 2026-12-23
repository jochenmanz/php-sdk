<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Generator;

/**
 * The sidecar sends the history of an instance once per connection, and then only what is new.
 */
class HistoryCacheTest extends WorkflowWorkerTestCase
{
    private const string GET_HISTORY = '/TaskHubSidecarService/GetInstanceHistory';

    /** @var list<string> instances whose history the worker has asked for */
    private array $read = [];

    /** @var array<string, list<array<string, mixed>>> by instance */
    private array $stored = [];

    private int $left = 0;

    public function testLaterTurnsContinueTheKnownHistory(): void
    {
        $this->work([[
            self::turn('a', [], self::started()),
            self::turn('a', [...self::started(), ...self::scheduled(1)], self::completed(1, 10), known: 0),
            self::turn('a', [...self::completed(1, 10), ...self::scheduled(2)], self::completed(2, 20), known: 3),
        ]]);

        self::assertSame(['scheduleTask', 'scheduleTask', 30], $this->outcomes());
        self::assertSame([], $this->read);
    }

    public function testAHistoryThatDoesNotFitIsReadAgain(): void
    {
        $this->stored = ['a' => [...self::started(), ...self::scheduled(1), ...self::completed(1, 10), ...self::scheduled(2)]];
        $this->work([[self::turn('a', [], self::completed(2, 20), known: 5)]]);

        self::assertSame([30], $this->outcomes());
        self::assertSame(['a'], $this->read);
    }

    public function testAWholeHistoryReplacesTheKnownOne(): void
    {
        $this->work([[
            self::turn('a', [...self::started(), ...self::scheduled(1)], self::completed(1, 10)),
            self::turn('a', [], self::started()), // it has continued as new
            self::turn('a', [...self::started(), ...self::scheduled(1)], self::completed(1, 1), known: 0),
        ]]);

        self::assertSame(['scheduleTask', 'scheduleTask', 'scheduleTask'], $this->outcomes());
        self::assertSame([], $this->read);
    }

    public function testAnotherConnectionStartsFromScratch(): void
    {
        $this->stored = ['a' => [...self::started(), ...self::scheduled(1)]];
        $this->work([
            [self::turn('a', [...self::started(), ...self::scheduled(1)], self::completed(1, 10))],
            [self::turn('a', [], self::completed(1, 10), known: 3)],
        ]);

        self::assertSame(['a'], $this->read, 'a history of another connection must not be used');
    }

    /**
     * @param list<list<string>> $connections work items of each connection
     */
    private function work(array $connections): void
    {
        $sum = static function (WorkflowContext $ctx): Generator {
            return (yield $ctx->callActivity('A')) + (yield $ctx->callActivity('A'));
        };
        $this->left = array_sum(array_map(count(...), $connections));
        $this->serve(new Registry()->workflow('Sum', $sum), array_map(
            fn(array $items): GrpcServer => new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $message) use ($items): void {
                if ($path === self::GET_WORK_ITEMS) {
                    $server->respond($stream, ...$items);

                    return;
                }
                $codec = new Codec();
                if ($path === self::GET_HISTORY) {
                    $id = $codec->decode('GetInstanceHistoryRequest', $message)['instanceId'];
                    $this->read[] = $id;
                    $server->respond($stream, $codec->encode('GetInstanceHistoryResponse', ['events' => $this->stored[$id]]));
                    $server->end($stream);

                    return;
                }
                self::answer($server, $stream);
                if ($path === self::HELLO) {
                    return;
                }
                $this->reported[] = $codec->decode('WorkflowResponse', $message);
                $this->left--;
                if ($this->left === 0) {
                    $this->loop?->stop();
                } elseif (count($this->reported) === count($items)) {
                    $server->close();
                }
            }),
            $connections,
        ));
    }

    /**
     * @return list<string|int> the kind of the first action of every turn, or the output of the workflow
     */
    private function outcomes(): array
    {
        return array_map(static function (array $answer): string|int {
            $action = array_diff_key($answer['actions'][0], ['id' => true, 'router' => true]);

            return isset($action['completeWorkflow'])
                ? json_decode($action['completeWorkflow']['result']['value'] ?? '"failed"', true)
                : (string) array_key_first($action);
        }, $this->reported);
    }

    /**
     * @param list<array<string, mixed>> $past
     * @param list<array<string, mixed>> $new
     * @param int $known events that the sidecar leaves out; 0 when it sends the whole history
     */
    private static function turn(string $id, array $past, array $new, int $known = 0): string
    {
        return new Codec()->encode('WorkItem', ['completionToken' => uniqid(), 'workflowRequest' => [
            'instanceId' => $id,
            'pastEvents' => $past,
            'newEvents' => $new,
            'cachedHistory' => $known === 0 ? null : ['eventCount' => $known],
        ]]);
    }

    /** @return list<array<string, mixed>> */
    private static function started(): array
    {
        return [['workflowStarted' => []], ['executionStarted' => ['name' => 'Sum']]];
    }

    /** @return list<array<string, mixed>> */
    private static function scheduled(int $id): array
    {
        return [['eventId' => $id, 'taskScheduled' => ['name' => 'A']]];
    }

    /** @return list<array<string, mixed>> */
    private static function completed(int $id, int $result): array
    {
        return [['taskCompleted' => ['taskScheduledId' => $id, 'result' => ['value' => (string) $result]]]];
    }
}
