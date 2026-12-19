<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class InvokeIntegrationTest extends IntegrationTestCase
{
    public function testInvoke(): void
    {
        $result = $this->doGet('/test/invoke');
        $this->assertTestPassed($result, 'Invoke');
    }
}
