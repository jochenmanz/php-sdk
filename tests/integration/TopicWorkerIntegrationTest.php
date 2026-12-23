<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use PHPUnit\Framework\TestCase;

/**
 * Events that a PHP worker receives from a real sidecar over a stream.
 */
class TopicWorkerIntegrationTest extends TestCase
{
    private string $seen;

    /** @var list<resource> */
    private array $workers = [];

    private DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = DaprClient::create(timeout: 20.0);
        $this->client->sidecar->awaitSidecarStarted(maxRetries: 30);
        $this->seen = (string) tempnam(sys_get_temp_dir(), 'topics');
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(proc_terminate(...), $this->workers);
        array_map(proc_close(...), $this->workers);
        unlink($this->seen);
    }

    public function testEventsAreHandledDroppedAndDeadLettered(): void
    {
        $topic = 'streamed-' . bin2hex(random_bytes(4));
        $this->startWorker($topic);
        $this->client->pubsub->publish('pubsub', $topic, ['id' => 1, 'name' => 'ü']);
        $this->client->pubsub->publish('pubsub', $topic, 'plain', contentType: 'text/plain');
        $this->client->pubsub->publish('pubsub', $topic, ['drop' => true]);

        self::assertEqualsCanonicalizing([
            $topic . ' {"id":1,"name":"ü"}',
            $topic . ' "plain"',
            $topic . ' {"drop":true}',
            $topic . '-dead {"drop":true}',
        ], $this->waitForLines(4));
    }

    public function testAStoppedWorkerFinishesItsEventAndExitsCleanly(): void
    {
        $topic = 'streamed-' . bin2hex(random_bytes(4));
        $worker = $this->startWorker($topic);
        $publisher = proc_open(
            [PHP_BINARY, '-r', 'require $argv[1]; Dapr\Client\DaprClient::create()->pubsub->publish("pubsub", $argv[2], ["slow" => 1]);', __DIR__ . '/../../vendor/autoload.php', $topic],
            [],
            $pipes,
        );
        self::assertIsResource($publisher);
        $this->waitForLines(1);
        proc_terminate($worker);

        self::assertSame("{$topic} finished", $this->waitForLines(2)[1]);
        for ($try = 0; $try < 100 && proc_get_status($worker)['running']; $try++) {
            usleep(50_000);
        }
        self::assertSame(0, proc_get_status($worker)['exitcode']);
        proc_close($publisher);
    }

    /**
     * @return resource
     */
    private function startWorker(string $topic)
    {
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/topic-worker.php', $topic],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['SEEN' => $this->seen] + getenv(),
        );
        self::assertIsResource($worker);
        $this->workers[] = $worker;
        // The worker reports each subscription once the sidecar has accepted it
        for ($ready = 0; $ready < 2; $ready++) {
            self::assertStringContainsString('Receiving', (string) fgets($pipes[2]));
        }

        return $worker;
    }

    /**
     * @return list<string>
     */
    private function waitForLines(int $count): array
    {
        for ($try = 0; $try < 400; $try++) {
            $lines = file($this->seen, FILE_IGNORE_NEW_LINES) ?: [];
            if (count($lines) >= $count) {
                return $lines;
            }
            usleep(50_000);
        }
        self::fail("Expected {$count} lines, got: " . implode(', ', $lines));
    }
}
