<?php

use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class LockHandlerTest extends DaprTests
{
    public function testTryLockReturnsTrueOnSuccess(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['success' => true])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->lock('lockstore', 'resource-1', 'owner-1', 60);

        $this->assertTrue($result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/lock/lockstore', $request);
        $this->assertRequestBody(
            json_encode([
                'resourceId' => 'resource-1',
                'lockOwner' => 'owner-1',
                'expiryInSeconds' => 60,
            ]),
            $request,
        );
    }

    public function testTryLockReturnsFalseOnFailure(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['success' => false])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->lock('lockstore', 'resource-1', 'owner-1', 60);

        $this->assertFalse($result);
    }

    public function testUnlockReturnsStatusString(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['status' => 0])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->unlock('lockstore', 'resource-1', 'owner-1');

        $this->assertSame(\Dapr\Client\UnlockStatus::Success, $result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/unlock/lockstore', $request);
        $this->assertRequestBody(
            json_encode([
                'resourceId' => 'resource-1',
                'lockOwner' => 'owner-1',
            ]),
            $request,
        );
    }

    public function testUnlockParsesStringStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['status' => 'SUCCESS'])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->unlock('lockstore', 'resource-1', 'owner-1');

        $this->assertSame(\Dapr\Client\UnlockStatus::Success, $result);
    }

    public function testUnlockReturnsInternalErrorOnMissingStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->unlock('lockstore', 'resource-1', 'owner-1');

        $this->assertSame(\Dapr\Client\UnlockStatus::InternalError, $result);
    }
}
