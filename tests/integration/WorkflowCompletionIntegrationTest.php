<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowCompletionIntegrationTest extends TestCase
{
    private const int POST_BARRIER_OBSERVATION_MS = 5_000;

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

        $handler = $this->workflowHandler(3.0);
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
        $output = null;
        $barrier = null;
        $barrierId = $id . '-barrier';
        $scheduled = [];
        $observationStarted = null;
        $barrierStartError = null;
        try {
            $scheduled[] = $id;
            $handler->scheduleNewWorkflow($workflow, instanceId: $id);
            $state = $this->observe($handler, $id, $worker, 30);
            $output = $state->getOutput();

            // Start independently of stream readiness. A completed barrier proves the worker received new work.
            $scheduled[] = $barrierId;
            try {
                $this->workflowHandler(10.0)->scheduleNewWorkflow('CompletionProbeBarrier', instanceId: $barrierId);
            } catch (SidecarUnavailable $error) {
                // The sidecar may have accepted the start before the HTTP request timed out.
                $barrierStartError = $error;
            }
            $barrier = $this->observe($handler, $barrierId, $worker, 10, $barrierStartError);
            if ($mode === 'after-ack' && $barrier->runtimeStatus === WorkflowStatus::COMPLETED) {
                $observationStarted = hrtime(true);
                $deadline = $observationStarted + (self::POST_BARRIER_OBSERVATION_MS * 1_000_000);
                while (hrtime(true) < $deadline && proc_get_status($worker)['running']) {
                    usleep(100_000);
                }
                self::assertTrue(proc_get_status($worker)['running'], 'Worker exited during duplicate observation.');
            }
        } finally {
            $observationEnded = hrtime(true);
            // Keep the worker available to process termination, and count only events before cleanup.
            $cleanupErrors = $this->cleanupWorkflows($handler, $scheduled);

            proc_terminate($worker, 9);
            proc_close($worker);
            rewind($trace);
            $events = [];
            while (($line = fgets($trace)) !== false) {
                $event = json_decode($line, true);
                if (is_array($event) && $event['ns'] <= $observationEnded) {
                    $events[] = $event;
                }
            }
            rewind($errors);
            $stderr = stream_get_contents($errors);
            fclose($trace);
            fclose($errors);

            $times = [];
            foreach ($events as $event) {
                $times[$event['event']][] = $event['ns'];
            }
            $fault = $times['fault-injected'][0] ?? null;
            $reconnect = null;
            foreach ($times['stream-open-attempt'] ?? [] as $openedAt) {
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
                'output' => $output,
                'postBarrierObservationMs' => $observationStarted === null
                    ? null
                    : intdiv($observationEnded - $observationStarted, 1_000_000),
                'cleanupErrors' => $cleanupErrors,
                'barrierStartError' => $barrierStartError?->getMessage(),
                'barrierState' => $barrier?->runtimeStatus->value,
                'activityRuns' => count($times['activity-body'] ?? []),
                'orchestrationRuns' => count($times['orchestration-body'] ?? []),
                'faultToStreamOpenAttemptMs' =>
                    $fault !== null && $reconnect !== null ? intdiv($reconnect - $fault, 1_000_000) : null,
                'faultToSecondTargetRunMs' =>
                    $fault !== null && $redelivery !== null ? intdiv($redelivery - $fault, 1_000_000) : null,
                'events' => $events,
                'workerStderr' => $stderr,
            ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
                . "\n");
        }

        self::assertCount(1, $times['fault-injected'] ?? []);
        self::assertCount($mode === 'after-ack' ? 1 : 0, $times['completion-acknowledged'] ?? []);
        self::assertNotNull($reconnect);
        self::assertGreaterThanOrEqual($fault, $reconnect);
        self::assertSame(WorkflowStatus::COMPLETED, $barrier?->runtimeStatus);
        $barrierReceived = $times['barrier-body'][0] ?? null;
        self::assertNotNull($barrierReceived, 'The probe worker did not receive the barrier.');
        self::assertGreaterThanOrEqual($reconnect, $barrierReceived);
        self::assertSame(WorkflowStatus::COMPLETED, $state?->runtimeStatus);
        if ($mode === 'before-send') {
            self::assertNotNull($redelivery);
            self::assertGreaterThanOrEqual($reconnect, $redelivery);
            self::assertIsInt($output);
            self::assertGreaterThanOrEqual(2, $output);
            self::assertLessThanOrEqual(count($runs), $output);
        } else {
            // The output identifies the body execution whose completion made it into workflow state.
            self::assertSame(1, $output);
        }
        self::assertSame([], $cleanupErrors, implode("\n", $cleanupErrors));
    }

    /**
     * @param list<string> $scheduled
     * @return list<string>
     */
    private function cleanupWorkflows(WorkflowHandler $handler, array $scheduled): array
    {
        $errors = [];
        foreach ($scheduled as $id) {
            try {
                if (!$handler->getWorkflowState($id)->runtimeStatus->isTerminal()) {
                    $handler->terminateWorkflow($id);
                    $handler->waitForWorkflowCompletion($id, timeoutSeconds: 3.0, pollIntervalMs: 100);
                }
                $handler->purgeWorkflow($id);
            } catch (Throwable $error) {
                if (!($error instanceof DaprException && $error->getStatusCode() === 404)) {
                    $errors[] = "$id: " . $error->getMessage();
                }
            }
        }

        return $errors;
    }

    private function workflowHandler(float $timeout): WorkflowHandler
    {
        return new WorkflowHandler(new GuzzleTransport(DaprHttpClient::create([
            'base_uri' => getenv('DAPR_HTTP_URL') ?: 'http://localhost:3500',
            'timeout' => $timeout,
        ])));
    }

    /** @param resource $worker */
    private function observe(
        WorkflowHandler $handler,
        string $id,
        mixed $worker,
        int $seconds,
        ?SidecarUnavailable $startError = null,
    ): WorkflowState {
        $deadline = hrtime(true) + ($seconds * 1_000_000_000);
        $state = null;
        do {
            try {
                $state = $handler->getWorkflowState($id);
                if ($state->runtimeStatus->isTerminal()) {
                    return $state;
                }
            } catch (DaprException $error) {
                if ($startError === null || $error->getStatusCode() !== 404 && !$error instanceof SidecarUnavailable) {
                    throw $error;
                }
            }
            if (!proc_get_status($worker)['running']) {
                break;
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);

        if ($state === null && $startError !== null) {
            throw $startError;
        }

        self::assertNotNull($state);
        return $state;
    }
}
