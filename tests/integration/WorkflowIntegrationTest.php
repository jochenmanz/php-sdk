<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Workflow\HistoryEvent;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

/**
 * Workflows that a PHP worker serves for a real sidecar. The worker finds its gRPC port through `DAPR_GRPC_PORT`.
 */
class WorkflowIntegrationTest extends TestCase
{
    private const string APP = '127.0.0.1:9503';

    /** @var list<resource> */
    private array $processes = [];

    private DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = DaprClient::create(timeout: 20.0);
        $this->client->sidecar->awaitStarted(maxAttempts: 30);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(proc_terminate(...), $this->processes);
        array_map(proc_close(...), $this->processes);
        $this->processes = [];
    }

    public function testAWorkflowWithEverythingCompletes(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $id = $this->client->workflow->schedule('Everything', input: ['numbers' => [1, 2, 3]]);
        $running = $this->client->workflow->waitForStart($id, timeoutSeconds: 20);
        self::assertSame(WorkflowStatus::Running, $running->runtimeStatus);

        $this->client->workflow->raiseEvent($id, 'approved', ['by' => 'ada ü']);
        $state = $this->finish($id);

        self::assertSame(WorkflowStatus::Completed, $state->runtimeStatus);
        self::assertSame(
            ['doubled' => [2, 4, 6], 'child' => 4, 'retried' => 'third time', 'event' => ['by' => 'ada ü']],
            $state->getOutput(),
        );
        self::assertSame('started', $state->getCustomStatus());
    }

    public function testAResultTheSidecarCannotTakeFailsTheWorkflow(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);

        $state = $this->finish($this->client->workflow->schedule('TooLarge'));

        self::assertSame(WorkflowStatus::Failed, $state->runtimeStatus);
        self::assertStringContainsString('too large', (string) $state->getFailureMessage());
    }

    public function testAFinishedWorkflowCanBeInspectedListedAndRerun(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $prefix = 'child-' . bin2hex(random_bytes(4));
        $id = $this->client->workflow->schedule('Child', input: 3, instanceId: "{$prefix}-1");
        $output = $this->finish($id)->getOutput();

        $history = $this->client->workflow->getHistory($id);
        $step = array_find($history, static fn(HistoryEvent $event): bool => $event->type === 'taskScheduled');
        self::assertNotNull($step);
        $done = array_find($history, static fn(HistoryEvent $event): bool => $event->scheduledId === $step->id);
        self::assertSame('taskCompleted', $done?->type);

        self::assertSame($output, $this->finish($this->client->workflow->rerun($id, $step->id))->getOutput());
        $changed = $this->client->workflow->rerunWithInput($id, $step->id, 20, "{$prefix}-2");
        self::assertSame(40, $this->finish($changed)->getOutput());

        $ids = iterator_to_array($this->client->workflow->listInstanceIds($prefix, pageSize: 1), false);
        self::assertEqualsCanonicalizing(["{$prefix}-1", "{$prefix}-2"], $ids);
    }

    public function testJobsAreListedAndDeletedByPrefix(): void
    {
        $prefix = 'job-' . bin2hex(random_bytes(4));
        foreach (["{$prefix}-a", "{$prefix}-b"] as $name) {
            $this->client->jobs->schedule($name, ['name' => $name], schedule: '@yearly');
        }
        $names = fn(): array => array_values(array_filter(
            array_column($this->client->jobs->list(), 'name'),
            static fn(string $name): bool => str_starts_with($name, $prefix),
        ));

        self::assertEqualsCanonicalizing(["{$prefix}-a", "{$prefix}-b"], $names());
        self::assertSame(['name' => "{$prefix}-a"], $this->client->jobs->get("{$prefix}-a")?->data);
        $this->client->jobs->deleteByPrefix("{$prefix}-");
        self::assertSame([], $names());
    }

    public function testAnotherWorkerTakesOverFromOneThatDied(): void
    {
        $first = $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $id = $this->client->workflow->schedule('Everything', input: ['numbers' => [5]]);
        $this->client->workflow->waitForStart($id, timeoutSeconds: 20);
        proc_terminate($first, 9);
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        // Until the sidecar has noticed both changes, it may reject the event
        for ($try = 0; true; $try++) {
            try {
                $this->client->workflow->raiseEvent($id, 'approved', true);
                break;
            } catch (\Dapr\Exceptions\DaprException $failure) {
                $try < 50 ? usleep(200_000) : throw $failure;
            }
        }

        self::assertSame([10], $this->finish($id)->getOutput()['doubled']);
    }

    public function testAWorkflowUsesAnotherApp(): void
    {
        $http = getenv('DAPR_TEST_OTHER_HTTP_PORT') ?: '3502';
        $grpc = getenv('DAPR_TEST_OTHER_GRPC_PORT') ?: '3512';
        $other = DaprClient::create(new SidecarConfig("http://localhost:{$http}"), timeout: 20.0);
        $other->sidecar->awaitStarted(maxAttempts: 30);
        $worker = [PHP_BINARY, __DIR__ . '/workflow-worker.php'];
        $this->start($worker, ['TEST_APP' => 'other', 'DAPR_HTTP_PORT' => $http, 'DAPR_GRPC_PORT' => $grpc]);
        // Dapr holds a workflow back that calls an app without a connected worker. A request in the instant in which a
        // worker connects may hang, hence the short timeout.
        $probe = DaprClient::create(new SidecarConfig("http://localhost:{$http}"), timeout: 2.0)->workflow;
        $this->waitUntil(static function () use ($probe): bool {
            try {
                $id = $probe->schedule('AppId');

                return $probe->waitForCompletion($id, timeoutSeconds: 2)->getOutput() === 'other';
            } catch (\Dapr\Exceptions\DaprException|\Dapr\Exceptions\WaitTimedOut) {
                return false;
            }
        });
        $this->start($worker, ['TEST_APP' => 'this']);

        $id = $this->client->workflow->schedule('AcrossApps', $other->metadata->get()->id);
        [$here, $activity, $child, $started] = $this->finish($id)->getOutput();
        self::assertSame(['this', 'other', 'other'], [$here, $activity, $child]);
        $state = $other->workflow->waitForCompletion($started, timeoutSeconds: 30);
        self::assertSame('other', $state->getOutput());
    }

    public function testStartedWorkflowsSurviveContinueAsNew(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php'], ['TEST_APP' => 'this']);
        $id = $this->client->workflow->schedule('Repeat', 2);

        self::assertSame('done', $this->finish($id)->getOutput());
        foreach ([2, 1, 0] as $left) {
            self::assertSame('this', $this->finish("{$id}-{$left}")->getOutput());
        }
    }

    public function testRandomIdsLastForOneGeneration(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $pairs = $this->finish($this->client->workflow->schedule('RandomIds', []))->getOutput();

        foreach ($pairs as [$sent, $replayed]) {
            self::assertSame($sent, $replayed);
        }
        self::assertCount(3, array_unique(array_column($pairs, 0)));
    }

    public function testRunningInstancesSurviveAChangeOfTheirWorkflows(): void
    {
        $workflows = $this->client->workflow;
        $first = $this->start([PHP_BINARY, __DIR__ . '/versioned-worker.php', 'first']);
        $before = $workflows->schedule('Patched');
        $old = $workflows->schedule('Versioned');
        foreach ([$before, $old] as $id) {
            $workflows->waitForStart($id, timeoutSeconds: 20);
        }
        $this->waitUntil(fn(): bool => in_array(
            'taskCompleted',
            array_column($this->client->workflow->getHistory($before), 'type'),
            true,
        ));
        $this->stop($first);

        $second = $this->start([PHP_BINARY, __DIR__ . '/versioned-worker.php', 'second']);
        $after = $workflows->schedule('Patched');
        $new = $workflows->schedule('Versioned');
        foreach ([$before, $after, $old, $new] as $id) {
            $workflows->raiseEvent($id, 'go');
        }

        self::assertSame(['start', 'late', 'end'], $this->finish($before)->getOutput());
        self::assertSame(['start', 'early', 'late', 'end'], $this->finish($after)->getOutput());
        self::assertSame('v2', $this->finish($new)->getOutput());
        $this->waitUntil(static fn(): bool => $workflows->getState($old)->runtimeStatus === WorkflowStatus::Stalled);

        $this->stop($second);
        $this->start([PHP_BINARY, __DIR__ . '/versioned-worker.php', 'first']);
        self::assertSame('v1', $this->finish($old)->getOutput());
    }

    public function testADispatchingWorkerRunsTheWorkInTheApp(): void
    {
        $this->start([PHP_BINARY, '-S', self::APP, __DIR__ . '/workflow-app.php']);
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php', 'http://' . self::APP]);

        $state = $this->finish($this->client->workflow->schedule('Where'));

        self::assertSame('cli-server', $state->getOutput());
    }

    /**
     * @param Closure(): bool $isDone
     */
    private function waitUntil(Closure $isDone): void
    {
        for ($try = 0; !$isDone(); $try++) {
            self::assertLessThan(200, $try, 'Expected the change within 20 seconds');
            usleep(100_000);
        }
    }

    /**
     * @param resource $process
     */
    private function stop($process): void
    {
        proc_terminate($process);
        $this->waitUntil(static fn(): bool => !proc_get_status($process)['running']);
    }

    private function finish(string $id): WorkflowState
    {
        return $this->client->workflow->waitForCompletion($id, timeoutSeconds: 30);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     *
     * @return resource
     */
    private function start(array $command, array $environment = [])
    {
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open($command, [1 => $null, 2 => $null], $pipes, env_vars: ['APP_API_TOKEN' => 'secret'] + $environment + getenv());
        self::assertIsResource($process);

        return $this->processes[] = $process;
    }
}
