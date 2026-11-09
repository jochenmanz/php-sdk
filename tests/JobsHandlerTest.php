<?php

declare(strict_types=1);

use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\PromiseHandler;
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
        $promiseHandler = new PromiseHandler();

        return new JobsHandler($client, $promiseHandler);
    }

    public function testScheduleJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->scheduleJob('my-job', ['task' => 'backup'], schedule: '@every 1m', repeats: 5);
        $this->assertTrue(true);
    }

    public function testGetJob(): void
    {
        $handler = $this->createHandler([new Response(200, [], '{"name":"my-job","data":{"task":"backup"}}')]);
        $result = $handler->getJob('my-job');

        $this->assertSame('my-job', $result['name']);
        $this->assertSame(['task' => 'backup'], $result['data']);
    }

    public function testDeleteJob(): void
    {
        $handler = $this->createHandler([new Response(204)]);
        $handler->deleteJob('my-job');
        $this->assertTrue(true);
    }
}
