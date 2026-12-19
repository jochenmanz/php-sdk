<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class ConfigurationIntegrationTest extends IntegrationTestCase
{
    public function testAMissingKeyReadsAsNoItems(): void
    {
        $result = $this->doGet('/test/configuration');
        $this->assertTestPassed($result, 'Configuration');
    }
}
