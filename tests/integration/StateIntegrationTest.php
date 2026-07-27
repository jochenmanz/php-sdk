<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class StateIntegrationTest extends IntegrationTestCase
{
    public function testStateOperations(): void
    {
        $result = $this->doGet('/test/state');
        $this->assertTestPassed($result, 'State');
    }

    public function testStateConcurrency(): void
    {
        $result = $this->doGet('/test/state/concurrency');
        $this->assertTestPassed($result, 'State Concurrency');
    }

    public function testStateTransactions(): void
    {
        $result = $this->doGet('/test/state/transactions');
        $this->assertTestPassed($result, 'State Transactions');
    }
}
