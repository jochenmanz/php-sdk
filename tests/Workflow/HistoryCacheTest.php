<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Concurrency\Concurrent;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Internal\Worker\DispatchFailure;
use Dapr\Workflow\Internal\Worker\HistoryCache;
use Dapr\Workflow\Internal\Worker\PastEvents;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;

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

    public function testAKnownHistoryOfAnotherLengthIsReadAgain(): void
    {
        $this->stored = ['a' => [...self::started(), ...self::scheduled(1), ...self::completed(1, 10), ...self::scheduled(2)]];
        $this->work([[
            self::turn('a', self::started(), []),
            self::turn('a', [], self::completed(2, 20), known: 5),
        ]]);

        self::assertSame(['scheduleTask', 30], $this->outcomes());
        self::assertSame(['a'], $this->read);
    }

    /**
     * The sidecar counts events per instance, so the number may fit by chance.
     */
    public function testTheHistoryOfAnEarlierRunIsNotUsed(): void
    {
        $this->stored = ['a' => [...self::started(), ...self::scheduled(1), ...self::completed(1, 1)]];
        $this->work([[
            self::turn('a', [...self::started(), ...self::scheduled(1), ...self::completed(1, 100)], [], run: 'first'),
            self::turn('a', self::scheduled(2), self::completed(2, 2), known: 4, run: 'second'),
        ]]);

        self::assertSame(['a'], $this->read);
    }

    public function testNothingIsKeptOfARunThatHasEnded(): void
    {
        $this->stored = ['a' => [...self::started(), ...self::scheduled(1), ...self::completed(1, 1), ...self::scheduled(2)]];
        $past = [...self::started(), ...self::scheduled(1), ...self::completed(1, 100), ...self::scheduled(2)];
        $this->work([[
            self::turn('a', $past, self::completed(2, 20)),
            self::turn('a', [], self::completed(2, 20), known: 5), // rerun: Dapr keeps the execution ID
        ]]);

        self::assertSame([120, 21], $this->outcomes());
    }

    /**
     * Two reruns of one instance have its execution ID, so nothing tells their histories apart.
     */
    public function testNothingIsKeptOfARerun(): void
    {
        $rerun = [['eventId' => 1, 'taskScheduled' => ['name' => 'A', 'rerunParentInstanceInfo' => ['instanceID' => 's']]]];
        $this->stored = ['a' => [...self::started(), ...$rerun, ...self::completed(1, 1), ...self::scheduled(2)]];
        $this->work([[
            self::turn('a', [...self::started(), ...$rerun, ...self::completed(1, 100)], []),
            self::turn('a', self::scheduled(2), self::completed(2, 20), known: 4),
        ]]);

        self::assertSame(['scheduleTask', 21], $this->outcomes());
        self::assertSame(['a'], $this->read);
    }

    public function testPatchesOfEarlierTurnsAreRepeatedInEveryAnswer(): void
    {
        $patched = [['workflowStarted' => ['version' => ['patches' => ['fraud-check']]]], self::started()[1]];
        $workflow = static function (WorkflowContext $ctx): void {
            $ctx->isPatched('fraud-check');
            $ctx->callActivity('A')->await();
            throw new \RuntimeException('no');
        };
        $this->work([[
            self::turn('a', $patched, []),
            self::turn('a', self::scheduled(1), self::completed(1, 1), known: 2),
            // Without the workflow, the instance waits for a worker that has it.
            self::turn('b', [$patched[0], ['executionStarted' => ['name' => 'Gone']]], []),
            self::turn('b', self::scheduled(1), self::completed(1, 1), known: 2),
        ]], $workflow);

        self::assertSame(['scheduleTask', 'failed', 'workflowVersionNotAvailable', 'workflowVersionNotAvailable'], $this->outcomes());
        self::assertSame(array_fill(0, 4, ['fraud-check']), array_map(static fn(array $a): array => $a['version']['patches'], $this->reported));
    }

    public function testTheLeastRecentlyUsedHistoryIsForgottenFirst(): void
    {
        $history = [...self::started(), ...self::scheduled(1)];
        $this->stored = ['a' => $history, 'b' => $history, 'c' => $history];
        $server = $this->historyServer();
        $cache = new HistoryCache(new Channel($server->client), limit: 5_000); // two histories of three events
        $codec = new Codec();
        $past = $codec->decode('WorkflowRequest', $codec->encode('WorkflowRequest', ['pastEvents' => $history]))['pastEvents'];
        $seen = static fn(string $id): PastEvents => $cache->complete(['instanceId' => $id, 'pastEvents' => $past]);
        $again = static fn(string $id): PastEvents => $cache->complete(['instanceId' => $id, 'pastEvents' => [], 'cachedHistory' => ['eventCount' => 3]]);
        Concurrent::all(function () use ($seen, $again): void {
            $seen('a');
            $seen('b');
            $again('a');
            $seen('c');
            $again('a');
            $again('c');
            self::assertSame([], $this->read);
            self::assertCount(3, $again('b')->events);
        });

        self::assertSame(['b'], $this->read);
    }

    public function testTheTextOfTheEventsCountsTowardsTheMemory(): void
    {
        $server = $this->historyServer();
        $cache = new HistoryCache(new Channel($server->client), limit: 5_000);
        $this->stored = ['a' => self::started()];
        $large = [['eventId' => 1, 'taskScheduled' => ['name' => 'Report', 'taskExecutionId' => '', 'input' => ['value' => str_repeat('x', 10_000)]]]];
        Concurrent::all(static function () use ($cache, $large): void {
            $cache->complete(['instanceId' => 'a', 'pastEvents' => []]);
            $cache->complete(['instanceId' => 'b', 'pastEvents' => $large]);
            $cache->complete(['instanceId' => 'a', 'pastEvents' => [], 'cachedHistory' => ['eventCount' => 0]]);
        });

        self::assertSame(['a'], $this->read, 'There was no room for both');
    }

    public function testAnIncompleteHistoryEndsTheConnection(): void
    {
        $this->stored = ['a' => self::started()];
        $server = $this->historyServer();
        $cache = new HistoryCache(new Channel($server->client));
        try {
            Concurrent::all(static fn(): PastEvents => $cache->complete([
                'instanceId' => 'a',
                'pastEvents' => [],
                'cachedHistory' => ['eventCount' => 3],
            ]));
            self::fail('The workflow would run with a part of its history');
        } catch (DispatchFailure $failure) {
            self::assertFalse($failure->permanent, 'The next connection may get it');
        }
    }

    private function historyServer(): GrpcServer
    {
        return new GrpcServer(function (GrpcServer $server, int $stream, string $_, string $message): void {
            $this->sendHistory($server, $stream, $message);
        });
    }

    private function sendHistory(GrpcServer $server, int $stream, string $message): void
    {
        $codec = new Codec();
        $id = $codec->decode('GetInstanceHistoryRequest', $message)['instanceId'];
        $this->read[] = $id;
        $server->respond($stream, $codec->encode('GetInstanceHistoryResponse', ['events' => $this->stored[$id]]));
        $server->end($stream);
    }

    /**
     * @param list<list<string>> $connections work items of each connection
     */
    private function work(array $connections, ?\Closure $workflow = null): void
    {
        $workflow ??= static function (WorkflowContext $ctx): mixed {
            return ($ctx->callActivity('A')->await()) + ($ctx->callActivity('A')->await());
        };
        $this->left = array_sum(array_map(count(...), $connections));
        $this->serve(new Registry()->workflow('Sum', $workflow), array_map(
            fn(array $items): GrpcServer => new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $message) use ($items): void {
                if ($path === self::GET_WORK_ITEMS) {
                    $server->respond($stream, ...$items);

                    return;
                }
                $codec = new Codec();
                if ($path === self::GET_HISTORY) {
                    $this->sendHistory($server, $stream, $message);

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
    private static function turn(string $id, array $past, array $new, int $known = 0, string $run = 'run'): string
    {
        return new Codec()->encode('WorkItem', ['completionToken' => uniqid(), 'workflowRequest' => [
            'instanceId' => $id,
            'executionId' => ['value' => $run],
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
