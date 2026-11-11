<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class BindingIntegrationTest extends IntegrationTestCase
{
    public function testCronInputBindingReachesItsHandler(): void
    {
        $result = $this->doGet('/test/binding');
        $this->assertTestPassed($result, 'Cron binding');
    }
}
