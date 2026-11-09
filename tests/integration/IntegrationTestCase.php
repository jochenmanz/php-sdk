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
            'timeout' => 30.0,
            'connect_timeout' => 5.0,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        $this->waitForSidecar();
    }

    protected function waitForSidecar(int $maxAttempts = 30, int $delayMs = 1000): void
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            try {
                $response = $this->httpClient->get('/healthz');
                if ($response->getStatusCode() === 200 || $response->getStatusCode() === 204) {
                    return;
                }
            } catch (\Throwable) {
            }
            usleep($delayMs * 1000);
        }
        $this->fail('Dapr sidecar did not become healthy within timeout');
    }

    protected function doGet(string $path): array
    {
        $response = $this->httpClient->get($path);
        $body = (string) $response->getBody()->getContents();
        return json_decode($body, true) ?? [];
    }

    protected function doPost(string $path, array $data = []): array
    {
        $response = $this->httpClient->post($path, [
            'json' => $data,
        ]);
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

    protected function doTests(): array
    {
        return $this->doGet('/do_tests');
    }
}
