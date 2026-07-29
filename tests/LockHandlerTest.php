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

        $result = $handler->tryLock('lockstore', 'resource-1', 'owner-1', 60);

        $this->assertTrue($result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/lock/try-lock', $request);
        $this->assertRequestBody(
            json_encode([
                'storeName' => 'lockstore',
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

        $result = $handler->tryLock('lockstore', 'resource-1', 'owner-1', 60);

        $this->assertFalse($result);
    }

    public function testUnlockReturnsStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['status' => 'SUCCESS'])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $status = $handler->unlock('lockstore', 'resource-1', 'owner-1');

        $this->assertSame('SUCCESS', $status);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/lock/unlock', $request);
        $this->assertRequestBody(
            json_encode([
                'storeName' => 'lockstore',
                'resourceId' => 'resource-1',
                'lockOwner' => 'owner-1',
            ]),
            $request,
        );
    }

    public function testUnlockReturnsUnknownOnMissingStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $status = $handler->unlock('lockstore', 'resource-1', 'owner-1');

        $this->assertSame('UNKNOWN', $status);
    }
}
