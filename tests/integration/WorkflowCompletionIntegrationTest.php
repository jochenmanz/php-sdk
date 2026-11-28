<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowCompletionIntegrationTest extends TestCase
{
    public static function completionFaults(): iterable
    {
        yield 'activity never sent' => ['activity', 'before-send'];
        yield 'activity reply lost' => ['activity', 'after-ack'];
        yield 'orchestration never sent' => ['orchestration', 'before-send'];
        yield 'orchestration reply lost' => ['orchestration', 'after-ack'];
    }

    #[DataProvider('completionFaults')]
    public function testCompletionTransportFailure(string $target, string $mode): void
    {
        if (!extension_loaded('grpc')) {
            self::markTestSkipped('The completion probe requires ext-grpc.');
        }

        $handler = new WorkflowHandler(new GuzzleTransport(DaprHttpClient::create([
            'base_uri' => getenv('DAPR_HTTP_URL') ?: 'http://localhost:3500',
            'timeout' => 3.0,
        ])));
        $id = 'completion-probe-' . bin2hex(random_bytes(8));
        $workflow = $target === 'activity' ? 'CompletionProbeWithActivity' : 'CompletionProbeOrchestration';
        $trace = tmpfile();
        $errors = tmpfile();
        self::assertIsResource($trace);
        self::assertIsResource($errors);
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/workflow-completion-probe.php', $id, $target, $mode],
            [0 => ['file', '/dev/null', 'r'], 1 => $trace, 2 => $errors],
            $pipes,
        );
        self::assertIsResource($worker);

        $state = null;
        $barrier = null;
        $barrierId = $id . '-barrier';
        try {
            $handler->scheduleNewWorkflow($workflow, instanceId: $id);
            $state = $this->observe($handler, $id, $worker, 30);

            // A second instance proves the replacement stream can actually receive work, even when the
            // target reaches COMPLETED before reconnection. It does not contribute to the execution counts.
            $handler->scheduleNewWorkflow('CompletionProbeBarrier', instanceId: $barrierId);
            $barrier = $this->observe($handler, $barrierId, $worker, 10);
        } finally {
            proc_terminate($worker, 9);
            proc_close($worker);
            rewind($trace);
            $events = array_map(static fn(string $line): array => json_decode(
                $line,
                true,
                flags: JSON_THROW_ON_ERROR,
            ), array_filter(explode("\n", stream_get_contents($trace))));
            rewind($errors);
            $stderr = stream_get_contents($errors);
            fclose($trace);
            fclose($errors);

            $times = [];
            foreach ($events as $event) {
                $times[$event['event']][] = $event['ms'];
            }
            $fault = $times['fault-injected'][0] ?? null;
            $reconnect = null;
            foreach ($times['stream-open'] ?? [] as $openedAt) {
                if ($fault !== null && $openedAt > $fault) {
                    $reconnect = $openedAt;
                    break;
                }
            }
            $runs = $times[$target . '-body'] ?? [];
            $redelivery = $runs[1] ?? null;
            fwrite(STDERR, json_encode([
                'case' => "$target/$mode",
                'state' => $state?->runtimeStatus->value,
                'output' => $state?->getOutput(),
                'barrierState' => $barrier?->runtimeStatus->value,
                'activityRuns' => count($times['activity-body'] ?? []),
                'orchestrationRuns' => count($times['orchestration-body'] ?? []),
                'faultToStreamOpenMs' => $fault !== null && $reconnect !== null ? $reconnect - $fault : null,
                'faultToSecondTargetRunMs' => $fault !== null && $redelivery !== null ? $redelivery - $fault : null,
                'events' => $events,
                'workerStderr' => $stderr,
            ], JSON_THROW_ON_ERROR)
                . "\n");

            if ($state?->runtimeStatus->isTerminal()) {
                $handler->purgeWorkflow($id);
            }
            if ($barrier?->runtimeStatus->isTerminal()) {
                $handler->purgeWorkflow($barrierId);
            }
        }

        self::assertCount(1, $times['fault-injected'] ?? []);
        self::assertCount($mode === 'after-ack' ? 1 : 0, $times['completion-acknowledged'] ?? []);
        self::assertNotNull($reconnect);
        self::assertGreaterThanOrEqual($fault, $reconnect);
        self::assertSame(WorkflowStatus::COMPLETED, $barrier?->runtimeStatus);
        self::assertSame(WorkflowStatus::COMPLETED, $state?->runtimeStatus);
        if ($mode === 'before-send') {
            self::assertNotNull($redelivery);
            self::assertGreaterThanOrEqual($reconnect, $redelivery);
            self::assertIsInt($state->getOutput());
            self::assertGreaterThanOrEqual(2, $state->getOutput());
            self::assertLessThanOrEqual(count($runs), $state->getOutput());
        } else {
            // The output identifies the body execution whose completion made it into workflow state.
            self::assertSame(1, $state->getOutput());
        }
    }

    /** @param resource $worker */
    private function observe(WorkflowHandler $handler, string $id, mixed $worker, int $seconds): WorkflowState
    {
        $deadline = hrtime(true) + ($seconds * 1_000_000_000);
        do {
            $state = $handler->getWorkflowState($id);
            if ($state->runtimeStatus->isTerminal() || !proc_get_status($worker)['running']) {
                return $state;
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);

        return $state;
    }
}
