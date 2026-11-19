<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The default workflow worker against a token-protected sidecar: it authenticates every call with `DAPR_API_TOKEN`,
 * and a missing or wrong token ends `start()` at once with the sidecar's status.
 */
final class WorkflowAuthenticationIntegrationTest extends TestCase
{
    private string $grpcHost;
    private string $grpcPort;
    private string $grpcEndpoint;
    private string $token;
    private string $httpUrl;

    protected function setUp(): void
    {
        if (!extension_loaded('grpc')) {
            self::markTestSkipped('The workflow worker requires ext-grpc.');
        }
        $endpoint = getenv('DAPR_TEST_AUTH_GRPC_ENDPOINT');
        $token = getenv('DAPR_TEST_AUTH_TOKEN');
        $httpUrl = getenv('DAPR_TEST_AUTH_HTTP_URL');
        if ($endpoint === false || $token === false || $httpUrl === false) {
            self::markTestSkipped(
                'Set DAPR_TEST_AUTH_GRPC_ENDPOINT, DAPR_TEST_AUTH_HTTP_URL and DAPR_TEST_AUTH_TOKEN to a '
                . 'token-protected sidecar with workflows.',
            );
        }
        $parts = parse_url(str_contains($endpoint, '://') ? $endpoint : 'http://' . $endpoint);
        self::assertIsArray($parts);
        $this->grpcHost = $parts['host'];
        $this->grpcPort = (string) $parts['port'];
        $this->grpcEndpoint = $endpoint;
        $this->token = $token;
        $this->httpUrl = $httpUrl;
    }

    public function testDefaultWorkerCompletesAWorkflowWithAnActivity(): void
    {
        $workflows = new WorkflowHandler(new GuzzleTransport(new Client([
            'base_uri' => $this->httpUrl,
            'timeout' => 30.0,
            'headers' => ['dapr-api-token' => $this->token],
        ])));
        $worker = $this->startWorker();
        $instanceId = 'auth-' . bin2hex(random_bytes(8));
        try {
            // IntegrationManagement schedules IntegrationDouble: Hello, GetWorkItems and both completions must pass.
            $this->scheduleOnceAWorkerIsConnected($workflows, $worker, $instanceId);

            $deadline = microtime(true) + 30;
            do {
                $state = $workflows->getWorkflowState($instanceId);
                if ($state->runtimeStatus === WorkflowStatus::COMPLETED) {
                    break;
                }
                self::assertTrue(proc_get_status($worker)['running'], 'The authenticated worker must keep serving.');
                usleep(100_000);
            } while (microtime(true) < $deadline);

            self::assertSame(WorkflowStatus::COMPLETED, $state->runtimeStatus);
            self::assertSame(42, $state->getOutput());
        } finally {
            $this->stopWorker($worker);
            try {
                $workflows->purgeWorkflow($instanceId);
            } catch (Throwable) {
                // The instance may not exist when scheduling failed.
            }
        }
    }

    /** @return iterable<string, array{?string}> */
    public static function rejectedTokens(): iterable
    {
        yield 'missing token' => [null];
        yield 'wrong token' => ['incorrect-test-token'];
    }

    #[DataProvider('rejectedTokens')]
    public function testRejectedTokenEndsTheWorkerAtOnceWithTheSidecarStatus(?string $token): void
    {
        $probe = $this->runRejectionProbe($token, deadlineSeconds: 15.0);

        self::assertFalse($probe['timedOut'], 'A rejected token must end start(); stderr: ' . $probe['stderr']);
        $result = $probe['result'];
        self::assertIsArray($result, 'The probe must report how start() ended; stderr: ' . $probe['stderr']);
        self::assertSame('rejected', $result['outcome'], json_encode($result, JSON_THROW_ON_ERROR));
        // Dapr 1.19 answers both a missing and a wrong token with UNAUTHENTICATED.
        self::assertSame(16, $result['grpcStatus']);
        self::assertSame('Unauthorized', $result['details']);
        // The first reconnect would sleep at least a second.
        self::assertLessThan(1.0, $result['elapsed']);
        self::assertFalse($result['running']);

        // The sidecar's google.rpc.Status reaches the caller intact: field 1 (code) = 16 comes first.
        $details = $result['trailers']['grpc-status-details-bin'] ?? [];
        self::assertCount(1, $details);
        $status = base64_decode($details[0], true);
        self::assertIsString($status);
        self::assertStringStartsWith("\x08\x10", $status);
        self::assertStringContainsString('Unauthorized', $status);
        self::assertStringContainsString('type.googleapis.com/google.rpc.ErrorInfo', $status);
    }

    /**
     * The control for the probe's deadline: an accepted token keeps the worker serving, and the parent still ends and
     * reaps the probe on time.
     */
    public function testProbeOfAWorkerThatKeepsServingIsKilledAtItsDeadline(): void
    {
        $started = microtime(true);
        $probe = $this->runRejectionProbe($this->token, deadlineSeconds: 3.0);

        self::assertTrue($probe['timedOut'], 'An accepted token must keep start() serving.');
        self::assertNull($probe['result']);
        self::assertSame(9, $probe['termsig'], 'The parent must kill the probe at its deadline.');
        self::assertLessThan(8.0, microtime(true) - $started);
        if (is_dir('/proc')) {
            self::assertDirectoryDoesNotExist('/proc/' . $probe['pid'], 'The killed probe must be reaped.');
        }
    }

    /**
     * Runs `workflow-rejection-probe.php` with the given token, or none, and kills it if it has not exited by the
     * deadline. The probe is always reaped before this returns.
     *
     * @return array{timedOut: bool, result: ?array<string, mixed>, stderr: string, pid: int, termsig: int}
     */
    private function runRejectionProbe(#[\SensitiveParameter] ?string $token, float $deadlineSeconds): array
    {
        $probe = proc_open(
            [PHP_BINARY, __DIR__ . '/workflow-rejection-probe.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $this->workerEnvironment($token),
        );
        self::assertIsResource($probe, 'Unable to start the rejection probe.');
        $pid = proc_get_status($probe)['pid'];
        $deadline = microtime(true) + $deadlineSeconds;
        $output = [1 => '', 2 => ''];
        $timedOut = false;
        try {
            $open = [1 => $pipes[1], 2 => $pipes[2]];
            foreach ($open as $pipe) {
                stream_set_blocking($pipe, false);
            }
            while ($open !== []) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    $timedOut = true;
                    break;
                }
                $ready = array_values($open);
                $none = null;
                stream_select($ready, $none, $none, 0, (int) min(200_000, $remaining * 1_000_000));
                foreach ($open as $fd => $pipe) {
                    $output[$fd] .= (string) fread($pipe, 65_536);
                    if (feof($pipe)) {
                        unset($open[$fd]);
                    }
                }
            }
        } finally {
            $termsig = $this->reap($probe, $pipes, $deadline);
        }
        $result = $timedOut ? null : json_decode($output[1], true);

        return [
            'timedOut' => $timedOut,
            'result' => is_array($result) ? $result : null,
            'stderr' => $output[2],
            'pid' => $pid,
            'termsig' => $termsig,
        ];
    }

    /**
     * Waits for the process until the deadline, then kills it, and closes it.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     * @return int The signal that ended the process, 0 when it exited on its own
     */
    private function reap(mixed $process, array $pipes, float $deadline): int
    {
        $status = proc_get_status($process);
        while ($status['running'] && microtime(true) < $deadline) {
            usleep(20_000);
            $status = proc_get_status($process);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
            for ($attempt = 0; $attempt < 250 && $status['running']; $attempt++) {
                usleep(20_000);
                $status = proc_get_status($process);
            }
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);

        return $status['signaled'] ? $status['termsig'] : 0;
    }

    /** @return resource */
    private function startWorker(): mixed
    {
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/workflow-worker.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'a'],
                2 => ['file', '/dev/null', 'a'],
            ],
            $pipes,
            dirname(__DIR__, 2),
            $this->workerEnvironment($this->token),
        );
        self::assertIsResource($worker, 'Unable to start the workflow worker process.');

        return $worker;
    }

    /** @return array<string, string> */
    private function workerEnvironment(#[\SensitiveParameter] ?string $token): array
    {
        $environment = [
            ...getenv(),
            'DAPR_HOST' => $this->grpcHost,
            'DAPR_GRPC_PORT' => $this->grpcPort,
            'DAPR_GRPC_ENDPOINT' => $this->grpcEndpoint,
        ];
        unset($environment['DAPR_API_TOKEN']);
        if ($token !== null) {
            $environment['DAPR_API_TOKEN'] = $token;
        }

        return $environment;
    }

    /**
     * Dapr 1.19 refuses to start a workflow until a worker has connected, which only an authenticated worker can do.
     *
     * @param resource $worker
     */
    private function scheduleOnceAWorkerIsConnected(WorkflowHandler $workflows, mixed $worker, string $instanceId): void
    {
        $deadline = microtime(true) + 10;
        while (true) {
            try {
                $workflows->scheduleNewWorkflow('IntegrationManagement', 21, $instanceId);

                return;
            } catch (DaprException $error) {
                if (
                    !str_contains($error->getMessage(), 'no workflow worker is connected')
                    || microtime(true) > $deadline
                ) {
                    throw $error;
                }
                self::assertTrue(proc_get_status($worker)['running'], 'The authenticated worker must keep serving.');
                usleep(200_000);
            }
        }
    }

    /** @param resource $worker */
    private function stopWorker(mixed $worker): void
    {
        proc_terminate($worker);
        for ($attempt = 0; $attempt < 20 && proc_get_status($worker)['running']; $attempt++) {
            usleep(100_000);
        }
        if (proc_get_status($worker)['running']) {
            proc_terminate($worker, 9);
        }
        proc_close($worker);
    }
}
