<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class LockHandlerTest extends DaprTests
{
    public function testTryLockReturnsTrueOnSuccess(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['success' => true])),
        ]);
        $handler = $this->getNewLockHandler($stack->client);

        $result = $handler->lock('lock/store', 'resource-1', 'owner-1', 60);

        $this->assertTrue($result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/lock/lock%2Fstore', $request);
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

    public static function unlockStatuses(): iterable
    {
        yield [0, \Dapr\Client\UnlockStatus::Success];
        yield [1, \Dapr\Client\UnlockStatus::LockDoesNotExist];
        yield [2, \Dapr\Client\UnlockStatus::LockBelongsToOthers];
        yield ['LOCK_DOES_NOT_EXIST', \Dapr\Client\UnlockStatus::LockDoesNotExist];
        yield ['LOCK_BELONGS_TO_OTHERS', \Dapr\Client\UnlockStatus::LockBelongsToOthers];
        yield ['INTERNAL_ERROR', \Dapr\Client\UnlockStatus::InternalError];
        yield [99, \Dapr\Client\UnlockStatus::InternalError];
        yield ['unknown', \Dapr\Client\UnlockStatus::InternalError];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unlockStatuses')]
    public function testUnlockStatusFromWire(mixed $status, \Dapr\Client\UnlockStatus $expected): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: json_encode(['status' => $status]))]);
        self::assertSame($expected, $this->getNewLockHandler($stack->client)->unlock(
            'lock/store',
            'resource',
            'owner',
        ));
        self::assertSame('/v1.0-alpha1/unlock/lock%2Fstore', $stack->history[0]['request']->getUri()->getPath());
    }

    public function testLockRejectsNonBooleanSuccess(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"success":"true"}')]);

        try {
            $this->getNewLockHandler($stack->client)->lock('store', 'resource', 'owner', 60);
            self::fail('A non-boolean success field must be rejected.');
        } catch (\Throwable $failure) {
            self::assertInstanceOf(\Dapr\Exceptions\DaprThrowable::class, $failure);
            self::assertInstanceOf(\Dapr\Exceptions\DaprException::class, $failure);
            self::assertInstanceOf(\Dapr\Exceptions\MalformedResponse::class, $failure);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function scalarAnswers(): iterable
    {
        yield 'lock string' => ['lock', '"not-an-object"'];
        yield 'lock number' => ['lock', '123'];
        yield 'unlock string' => ['unlock', '"not-an-object"'];
        yield 'unlock null' => ['unlock', 'null'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scalarAnswers')]
    public function testAnAnswerThatIsNoObjectIsAMalformedResponse(string $operation, string $body): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200, body: $body)]);
        $handler = new \Dapr\Client\Handlers\LockHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $operation === 'lock' ? $handler->lock('store', 'r', 'o', 5) : $handler->unlock('store', 'r', 'o');
    }

    public function testAnEmptyAnswerMeansThatTheLockIsHeldByAnother(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{}')]); // Dapr omits a `false`

        self::assertFalse($this->getNewLockHandler($stack->client)->lock('store', 'resource', 'owner', 10));
    }

    public function testAListIsNoAnswerToALock(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '[{"success":true}]')]);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $this->getNewLockHandler($stack->client)->lock('store', 'resource', 'owner', 10);
    }
}
