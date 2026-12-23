<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

/**
 * Workflows that span two apps. Each app has a real sidecar and a PHP worker.
 */
class OtherAppWorkflowIntegrationTest extends TestCase
{
    private const string OTHER_APP = 'other-app';

    /** @var list<resource> */
    private array $workers = [];

    private DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = DaprClient::create(timeout: 20.0);
        $this->client->sidecar->awaitStarted(maxAttempts: 30);
        $this->startWorker();
        $this->startWorker([
            'DAPR_HTTP_PORT' => getenv('DAPR_TEST_OTHER_HTTP_PORT') ?: '3502',
            'DAPR_GRPC_PORT' => getenv('DAPR_TEST_OTHER_GRPC_PORT') ?: '3512',
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(proc_terminate(...), $this->workers);
        array_map(proc_close(...), $this->workers);
        $this->workers = [];
    }

    public function testAnActivitySeesTheHistoryOfTheWorkflowsAboveIt(): void
    {
        $id = $this->client->workflow->schedule('SharesHistory', self::OTHER_APP);
        $state = $this->client->workflow->waitForCompletion($id, timeoutSeconds: 45);

        self::assertSame(WorkflowStatus::Completed, $state->runtimeStatus, (string) $state->getFailureMessage());
        [$parent, $child] = $state->getOutput();
        self::assertSame([$id, 'SharesHistory', 42], [$parent['instance'], $parent['workflow'], $parent['doubled']]);
        self::assertSame([self::OTHER_APP, 'ReadsHistory', null], [$child['app'], $child['workflow'], $child['doubled']]);
        self::assertNotSame($parent['app'], $child['app']);
    }

    /**
     * @param array<string, string> $environment
     */
    private function startWorker(array $environment = []): void
    {
        $null = ['file', '/dev/null', 'w'];
        $command = [PHP_BINARY, __DIR__ . '/workflow-worker.php'];
        $worker = proc_open($command, [1 => $null, 2 => $null], $pipes, env_vars: $environment + getenv());
        self::assertIsResource($worker);
        $this->workers[] = $worker;
    }
}
