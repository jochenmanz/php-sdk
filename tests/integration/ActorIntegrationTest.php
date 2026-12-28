<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class ActorIntegrationTest extends IntegrationTestCase
{
    public function testActorProxy(): void
    {
        $result = $this->doGet('/test/actors');
        $this->assertTestPassed($result, 'Actor');
    }

    public function testACallIsRefusedWhileAnAbandonedOneStillRuns(): void
    {
        $result = $this->doGet('/test/actors/abandoned');
        $this->assertTestPassed($result, 'Actor call without a caller');
    }

    public function testReminderAndTimerFire(): void
    {
        $result = $this->doGet('/test/actors/callbacks');
        $this->assertTestPassed($result, 'Actor reminder and timer');
    }
}
