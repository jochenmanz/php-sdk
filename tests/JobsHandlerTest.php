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
    private function createHandler(array $responses): JobsHandler
    {
        $mock = new MockHandler($responses);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        return new JobsHandler(new \Dapr\Client\Transport\GuzzleTransport($client));
    }

    public function testScheduleJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->schedule('my-job', ['task' => 'backup'], schedule: '@every 1m', repeats: 5);
        $this->assertTrue(true);
    }

    public function testGetJob(): void
    {
        $handler = $this->createHandler([new Response(200, [], '{"name":"my-job","schedule":"@every 1m","repeats":5,"data":{"task":"backup"}}')]);
        $result = $handler->get('my-job');

        $this->assertSame('my-job', $result->name);
        $this->assertSame('@every 1m', $result->schedule);
        $this->assertSame(5, $result->repeats);
        $this->assertSame(['task' => 'backup'], $result->data);
    }

    public function testDeleteJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->delete('my-job');
        $this->assertTrue(true);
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
