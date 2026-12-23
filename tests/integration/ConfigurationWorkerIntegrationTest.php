<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Configuration\ConfigurationWorker;
use PHPUnit\Framework\TestCase;

/**
 * Changes of a real Redis configuration store that a worker receives over a stream.
 */
class ConfigurationWorkerIntegrationTest extends TestCase
{
    public function testTheWorkerFollowsTheStore(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitSidecarStarted(maxRetries: 30);
        $key = 'followed-' . bin2hex(random_bytes(4));
        $this->redis("SET {$key} on||1");

        $steps = ["SET {$key} off||2", "SET unrelated-{$key} x||1", "DEL {$key}"];
        $seen = [];
        $worker = null;
        $worker = new ConfigurationWorker('configstore', function (ConfigurationUpdate $update) use (
            $key,
            &$steps,
            &$seen,
            &$worker,
        ): void {
            $seen[] = [$update->items[$key]->value ?? null, $update->deletedKeys];
            if (count($seen) === 3) {
                $worker?->stop();

                return;
            }
            $this->redis(array_shift($steps));
            if (count($steps) === 2) {
                $this->redis(array_shift($steps));
            }
        }, keys: [$key], client: $client);

        Concurrent::race($worker->run(...), static function (): void {
            Concurrent::delay(30.0);
            self::fail('Expected three updates within 30 seconds');
        });

        self::assertSame([['on', []], ['off', []], [null, [$key]]], $seen);
    }

    private function redis(string $command): void
    {
        $redis = stream_socket_client('tcp://' . (getenv('DAPR_TEST_REDIS') ?: '127.0.0.1:6379'), timeout: 5.0);
        self::assertIsResource($redis);
        fwrite($redis, "{$command}\r\n");
        self::assertContains(trim((string) fgets($redis)), ['+OK', ':1']);
        fclose($redis);
    }
}
