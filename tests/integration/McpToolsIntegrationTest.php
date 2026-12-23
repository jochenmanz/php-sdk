<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use PHPUnit\Framework\TestCase;

/**
 * The tools of `mcp-server.php`, which the sidecar offers as workflows.
 */
class McpToolsIntegrationTest extends TestCase
{
    public function testToolsAreListedAndCalled(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $run = static function (string $operation, array $input) use ($client): array {
            $id = $client->workflow->schedule("dapr.internal.mcp.weather.{$operation}", ['mcpServerName' => 'weather', ...$input]);
            $state = $client->workflow->waitForCompletion($id, timeoutSeconds: 30);

            return $state->getOutput() ?? self::fail((string) $state->getFailureMessage());
        };

        self::assertSame(['forecast'], array_column($run('ListTools', [])['tools'], 'name'));
        self::assertSame(
            [['type' => 'text', 'text' => 'sunny in Berlin']],
            $run('CallTool.forecast', ['toolName' => 'forecast', 'arguments' => ['city' => 'Berlin']])['content'],
        );
    }
}
