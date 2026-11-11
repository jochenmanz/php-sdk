<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class JobsIntegrationTest extends IntegrationTestCase
{
    public function testScheduledJobCallsBackWithItsData(): void
    {
        $result = $this->doGet('/test/jobs');
        $this->assertTestPassed($result, 'Jobs');
    }
}
