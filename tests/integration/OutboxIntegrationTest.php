<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\StateTransactionRequest;
use PHPUnit\Framework\TestCase;

/**
 * A state transaction whose event is published by the sidecar.
 */
class OutboxIntegrationTest extends TestCase
{
    public function testTheStoreKeepsTheValueAndTheTopicGetsTheEvent(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $seen = (string) tempnam(sys_get_temp_dir(), 'outbox');
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/topic-worker.php', 'outbox-events'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['SEEN' => $seen] + getenv(),
        );
        self::assertIsResource($worker);
        try {
            // The worker reports both of its subscriptions once the sidecar has accepted them
            fgets($pipes[2]);
            fgets($pipes[2]);
            $key = 'order-' . bin2hex(random_bytes(4));
            $client->state->transaction('outbox-store', [
                StateTransactionRequest::upsert($key, ['id' => $key, 'card' => 'secret']),
                StateTransactionRequest::upsert("{$key}-b", ['card' => 'secret']),
                StateTransactionRequest::outboxEvent($key, ['id' => $key]),
                StateTransactionRequest::outboxEvent("{$key}-b", ['id' => "{$key}-b"]),
            ]);

            self::assertEquals(['id' => $key, 'card' => 'secret'], $client->state->get('outbox-store', $key)->value);
            for ($try = 0; count($lines = file($seen, FILE_IGNORE_NEW_LINES)) < 2 && $try < 400; $try++) {
                usleep(50_000);
            }
            self::assertEqualsCanonicalizing([
                "outbox-events {\"id\":\"{$key}\"}",
                "outbox-events {\"id\":\"{$key}-b\"}",
            ], $lines);
        } finally {
            proc_terminate($worker);
            proc_close($worker);
            unlink($seen);
        }
    }
}
