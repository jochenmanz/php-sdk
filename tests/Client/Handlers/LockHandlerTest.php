<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\UnlockStatus;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class LockHandlerTest extends TestCase
{
    public function testALockIsHeldOnlyWhenTheSidecarSaysSo(): void
    {
        // Dapr omits a `false`.
        foreach (['{"success":true}' => true, '{"success":false}' => false, '{}' => false] as $answer => $isHeld) {
            self::assertSame($isHeld, self::dapr($answer)->lock->lock('store', 'resource', 'owner', 60), $answer);
        }
    }

    public function testAnUnlockTellsWhatHappened(): void
    {
        $answers = [
            '{"status":0}' => UnlockStatus::Success,
            '{"status":1}' => UnlockStatus::LockDoesNotExist,
            '{"status":2}' => UnlockStatus::LockBelongsToOthers,
            '{"status":"SUCCESS"}' => UnlockStatus::Success,
            '{"status":"LOCK_BELONGS_TO_OTHERS"}' => UnlockStatus::LockBelongsToOthers,
            '{"status":99}' => UnlockStatus::InternalError,
            '{"status":"unknown"}' => UnlockStatus::InternalError,
            '{}' => UnlockStatus::InternalError,
        ];
        foreach ($answers as $answer => $status) {
            self::assertSame($status, self::dapr($answer)->lock->unlock('store', 'resource', 'owner'), $answer);
        }
    }

    private static function dapr(string $answer): DaprClient
    {
        return DaprClient::over(new MockTransport([new Response(200, [], $answer)]));
    }
}
