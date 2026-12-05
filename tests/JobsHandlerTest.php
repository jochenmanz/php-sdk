<?php

declare(strict_types=1);

use Dapr\Client\Handlers\JobsHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class JobsHandlerTest extends TestCase
{
    private array $history = [];

    private function createHandler(array $responses): JobsHandler
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);

        return new JobsHandler(new \Dapr\Client\Transport\GuzzleTransport($client));
    }

    public function testScheduleJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->schedule(
            'my/job',
            ['task' => 'backup'],
            schedule: '@every 1m',
            repeats: 5,
            ttl: '1h',
            overwrite: false,
        );
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1.0/jobs/my%2Fjob', $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        ksort($body);
        self::assertSame(
            [
                'data' => ['task' => 'backup'],
                'overwrite' => false,
                'repeats' => 5,
                'schedule' => '@every 1m',
                'ttl' => '1h',
            ],
            $body,
        );
    }

    public function testGetJob(): void
    {
        $handler = $this->createHandler([new Response(
            200,
            [],
            '{"name":"my-job","schedule":"@every 1m","repeats":5,"data":{"task":"backup"}}',
        )]);
        $result = $handler->get('my-job');

        self::assertSame('GET', $this->history[0]['request']->getMethod());
        self::assertSame('/v1.0/jobs/my-job', $this->history[0]['request']->getUri()->getPath());

        $this->assertSame('my-job', $result->name);
        $this->assertSame('@every 1m', $result->schedule);
        $this->assertSame(5, $result->repeats);
        $this->assertSame(['task' => 'backup'], $result->data);
    }

    public function testGetReturnsNullForAJobTheSidecarDoesNotKnow(): void
    {
        $handler = $this->createHandler([
            new Response(404, [], '{"errorCode":"ERR_JOB_NOT_FOUND","message":"job not found"}'),
        ]);

        self::assertNull($handler->get('missing'));
    }

    public function testGetStillThrowsForOtherErrors(): void
    {
        $handler = $this->createHandler([new Response(500, [], '{"errorCode":"ERR_BOOM","message":"boom"}')]);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->get('job');
    }

    public function testDeleteJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->delete('my-job');
        self::assertSame('DELETE', $this->history[0]['request']->getMethod());
        self::assertSame('/v1.0/jobs/my-job', $this->history[0]['request']->getUri()->getPath());
    }

    public function testScheduleJobSendsATypedFailurePolicy(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(204), new Response(204)]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $handler = new JobsHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client(['handler' => $stack])));

        $handler->schedule('retry', dueTime: '10s', failurePolicy: \Dapr\Client\JobFailurePolicy::constant('5s', 3));
        $handler->schedule('once', dueTime: '10s', failurePolicy: \Dapr\Client\JobFailurePolicy::drop());

        $this->assertSame(
            '{"dueTime":"10s","failure_policy":{"constant":{"interval":"5s","maxRetries":3}}}',
            (string) $history[0]['request']->getBody(),
        );
        $this->assertSame('{"dueTime":"10s","failure_policy":{"drop":{}}}', (string) $history[1]['request']->getBody());
    }
}
