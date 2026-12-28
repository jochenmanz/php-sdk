<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\Job;
use Dapr\Client\JobFailurePolicy;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class JobsHandlerTest extends TestCase
{
    public function testAJobIsReadWithItsFailurePolicy(): void
    {
        $answer = '{"name":"a","schedule":"@every 1m","dueTime":"10s","repeats":5,"ttl":"1h","data":{"task":"backup"},'
            . '"failurePolicy":{"constant":{"interval":"5s","maxRetries":3}}}';

        self::assertEquals(
            new Job('a', ['task' => 'backup'], '@every 1m', '10s', 5, '1h', JobFailurePolicy::constant('5s', 3)),
            self::job($answer),
        );
    }

    /** The gRPC API of Dapr has these names. */
    public function testAFailurePolicyIsReadUnderBothOfItsNames(): void
    {
        self::assertEquals(JobFailurePolicy::constant('5s'), self::job('{"name":"a","failure_policy":{"constant":{"interval":"5s"}}}')?->failurePolicy);
    }

    public function testNoJobIsNull(): void
    {
        self::assertNull(self::job('null'));
        self::assertNull(DaprClient::over(new MockTransport([new Response(204)]))->jobs->get('a'));
    }

    public function testAPolicyLeavesTheDefaultsToDapr(): void
    {
        self::assertSame('{"constant":{"interval":"5s"}}', json_encode(JobFailurePolicy::constant('5s')));
    }

    public function testTheEnvelopeDapr119PutsAroundTheDataIsRemoved(): void
    {
        $type = '"@type":"type.googleapis.com/google.protobuf.Value"';
        self::assertSame(['n' => 1], self::job("{\"name\":\"a\",\"data\":{{$type},\"value\":{\"n\":1}}}")?->data);
        self::assertNull(self::job("{\"name\":\"a\",\"data\":{{$type},\"value\":null}}")?->data);
        self::assertSame(
            ['@type' => 'type.googleapis.com/shop.Order', 'value' => 1],
            self::job('{"name":"a","data":{"@type":"type.googleapis.com/shop.Order","value":1}}')?->data,
        );
    }

    private static function job(string $answer): ?Job
    {
        return DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->jobs->get('a');
    }
}
