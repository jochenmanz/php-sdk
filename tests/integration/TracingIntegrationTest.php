<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * A trace that arrives with a call, goes through this app and the sidecar, and reaches the subscriber of an event.
 */
class TracingIntegrationTest extends TestCase
{
    public function testAnEventBelongsToTheTraceOfTheCallThatPublishedIt(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $topic = 'traced-' . bin2hex(random_bytes(4));
        $seen = (string) tempnam(sys_get_temp_dir(), 'traced');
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
            $trace = bin2hex(random_bytes(16));
            $app = new DaprAppBuilder()
                ->daprClient($client)
                ->invocation('order', static fn() => $client->pubsub->publish('pubsub', $topic, ['trace' => '?']))
                ->build();
            $app->handle(new ServerRequest('POST', '/order', ['traceparent' => "00-{$trace}-00f067aa0ba902b7-01"]));

            for ($try = 0; ($lines = file($seen, FILE_IGNORE_NEW_LINES)) === [] && $try < 400; $try++) {
                usleep(50_000);
            }
            self::assertSame(["{$topic} {\"trace\":\"{$trace}\"}"], $lines);
        } finally {
            proc_terminate($worker);
            proc_close($worker);
            unlink($seen);
        }
    }
}
