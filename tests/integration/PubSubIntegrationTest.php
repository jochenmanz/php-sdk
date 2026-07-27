<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

class PubSubIntegrationTest extends IntegrationTestCase
{
    public function testPubSub(): void
    {
        $result = $this->doGet('/test/pubsub');
        $this->assertTestPassed($result, 'PubSub');
    }
}
