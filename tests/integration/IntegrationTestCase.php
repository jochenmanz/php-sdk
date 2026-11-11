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

    /** Decided once per process, pass or fail: later tests neither wait for nor probe the sidecar again. */
    private static ?bool $sidecarReady = null;

    protected function setUp(): void
    {
        $this->baseUrl = getenv('DAPR_TEST_BASE_URL') ?: $this->baseUrl;
        $this->httpClient = new Client([
            'base_uri' => $this->baseUrl,
            // A route that waits for a sidecar callback gives up after 20 seconds at most and reports; /do_tests,
            // which runs them all, sets its own longer timeout.
            'timeout' => 45.0,
            'connect_timeout' => 5.0,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        self::$sidecarReady ??= $this->waitForSidecar();
        if (!self::$sidecarReady) {
            $this->fail('The Dapr sidecar was not healthy when the suite started');
        }
    }

    /**
     * Waits until the sidecar answers, within one overall deadline. The stack is already up when the suite starts
     * (the workflow and CI steps sleep 10 to 15 seconds after `up`), and daprd needs a few seconds more to
     * initialize, so 30 seconds is generous. A stalled sidecar must fail here, not use up the CI job's time budget.
     *
     * @return bool whether the sidecar answered healthy before the deadline
     */
    protected function waitForSidecar(float $deadlineSeconds = 30.0, int $delayMs = 1000): bool
    {
        $deadline = microtime(true) + $deadlineSeconds;
        do {
            try {
                // The app's own /healthz would pass before the sidecar next to it is up, so ask the app about the
                // sidecar. Each probe is short: the route itself gives the sidecar 2 seconds to answer.
                $response = $this->httpClient->get('/test/sidecar', ['timeout' => 4.0, 'connect_timeout' => 2.0]);
                $body = json_decode((string) $response->getBody(), true);
                if (($body['healthy'] ?? false) === true) {
                    return true;
                }
            } catch (\Throwable) {
            }
            usleep($delayMs * 1000);
        } while (microtime(true) < $deadline);

        return false;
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
        // It runs every route above in turn, each of which may wait for a callback.
        $response = $this->httpClient->get('/do_tests', ['timeout' => 180.0]);

        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /**
     * Asserts that /do_tests ran this route and that it passed.
     */
    protected function assertRouteInDoTests(array $results, string $route): void
    {
        $this->assertArrayHasKey($route, $results['results'] ?? [], "/do_tests does not run {$route}");
        $this->assertTestPassed($results['results'][$route], $route);
    }
}
