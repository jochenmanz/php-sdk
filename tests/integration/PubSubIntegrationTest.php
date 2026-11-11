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

    public function testBulkSubscriptionDeliversEveryEntry(): void
    {
        $result = $this->doGet('/test/pubsub/bulk');
        $this->assertTestPassed($result, 'PubSub bulk');
    }

    public function testRawPayloadBulkSubscriptionDeliversTheDecodedPayload(): void
    {
        $result = $this->doGet('/test/pubsub/bulk-raw');
        $this->assertTestPassed($result, 'PubSub raw payload bulk');
    }

    public function testTopicWithAnEncodedDefaultRouteIsDelivered(): void
    {
        $result = $this->doGet('/test/pubsub/encoded-route');
        $this->assertTestPassed($result, 'PubSub encoded route');
    }
}
