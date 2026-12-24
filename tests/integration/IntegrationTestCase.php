<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    protected Client $httpClient;
    protected string $baseUrl = 'http://localhost:9502';

    protected function setUp(): void
    {
        $this->baseUrl = getenv('DAPR_TEST_BASE_URL') ?: $this->baseUrl;
        $this->httpClient = new Client([
            'base_uri' => $this->baseUrl,
            // Routes waiting on a sidecar callback time out after at most 20 seconds.
            'timeout' => 45.0,
            'connect_timeout' => 5.0,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }

    protected function doGet(string $path): array
    {
        $response = $this->httpClient->get($path);
        $body = (string) $response->getBody()->getContents();
        return json_decode($body, true) ?? [];
    }

    protected function assertTestPassed(array $result, string $testName = ''): void
    {
        $passed = $result['passed'] ?? false;
        if (!$passed) {
            $tests = $result['tests'] ?? [];
            $failures = array_filter($tests, fn(array $t): bool => !($t['passed'] ?? false));
            $messages = array_map(fn(array $t): string => "{$t['name']}: {$t['message']}", $failures);
            $this->fail(
                ($testName !== '' ? "{$testName}: " : '')
                . 'Tests failed: ' . implode('; ', $messages)
            );
        }
        $this->assertTrue($passed, $testName . ' tests did not pass');
    }
}
