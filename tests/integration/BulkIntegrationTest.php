<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\State\StateItem;
use PHPUnit\Framework\TestCase;

/**
 * Calls that handle many things at once.
 */
class BulkIntegrationTest extends TestCase
{
    private DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = DaprClient::create(timeout: 20.0);
        $this->client->sidecar->awaitStarted(maxAttempts: 30);
    }

    public function testManyEventsArePublishedInOneCall(): void
    {
        $topic = 'bulk-' . bin2hex(random_bytes(4));
        $seen = (string) tempnam(sys_get_temp_dir(), 'bulk');
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/topic-worker.php', $topic],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['SEEN' => $seen] + getenv(),
        );
        self::assertIsResource($worker);
        try {
            // The worker reports both of its subscriptions once the sidecar has accepted them
            fgets($pipes[2]);
            fgets($pipes[2]);
            self::assertFalse($this->client->pubsub->publishBulk('pubsub', $topic, [['id' => 1], ['id' => 2]])->hasFailedMessages());

            for ($try = 0; count($lines = file($seen, FILE_IGNORE_NEW_LINES)) < 2 && $try < 400; $try++) {
                usleep(50_000);
            }
            self::assertEqualsCanonicalizing(["{$topic} {\"id\":1}", "{$topic} {\"id\":2}"], $lines);
        } finally {
            proc_terminate($worker);
            proc_close($worker);
            unlink($seen);
        }
    }

    public function testManyKeysAreReadInOneCall(): void
    {
        $key = 'bulk-' . bin2hex(random_bytes(4));
        $this->client->state->save('statestore', new StateItem("{$key}-a", 1), new StateItem("{$key}-b", ['n' => 2]));

        $items = $this->client->state->getBulk('statestore', ["{$key}-a", "{$key}-b", "{$key}-c"]);

        self::assertSame([1, ['n' => 2]], [$items["{$key}-a"]->value, $items["{$key}-b"]->value]);
        self::assertFalse($items["{$key}-c"]->found);
    }

    public function testOneAndAllSecretsAreRead(): void
    {
        $path = $this->client->secret->get('env-secrets', 'PATH');

        self::assertNotSame('', $path['PATH'] ?? '');
        self::assertSame($path, $this->client->secret->getBulk('env-secrets')['PATH'] ?? null);
    }
}
