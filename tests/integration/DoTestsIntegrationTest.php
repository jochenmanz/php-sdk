<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * `make integration-tests-all` runs /do_tests alone, so every check must be reachable from it.
 */
class DoTestsIntegrationTest extends IntegrationTestCase
{
    public function testDoTestsRunsEveryCheckAndAllPass(): void
    {
        $results = $this->doTests();

        foreach ([
            'test/actors',
            'test/actors/callbacks',
            'test/state',
            'test/state/concurrency',
            'test/state/transactions',
            'test/pubsub',
            'test/pubsub/bulk',
            'test/pubsub/bulk-raw',
            'test/pubsub/encoded-route',
            'test/invoke',
            'test/binding',
            'test/jobs',
        ] as $route) {
            $this->assertRouteInDoTests($results, $route);
        }
        $this->assertTrue($results['passed'] ?? false, '/do_tests did not pass');
    }
}
