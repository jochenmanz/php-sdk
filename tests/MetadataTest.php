<?php

require_once __DIR__ . '/DaprTests.php';

class MetadataTest extends DaprTests
{
    public function testSuccessfulMetadata()
    {
        $stack = $this->getHttpClientStack(
            [
                new \GuzzleHttp\Psr7\Response(
                    200, body: json_encode(
                           [
                               'id' => 'demo-actor',
                               'actors' => [
                                   [
                                       'type' => 'DemoActor',
                                       'count' => 1
                                   ]
                               ],
                               'extended' => [
                                   'cliPID' => '12301823',
                                   'appCommand' => 'uvicorn --port 3000 demo_actor_service:app'
                               ],
                               'components' => [
                                   [
                                       'name' => 'pubsub',
                                       'type' => 'pubsub.redis',
                                       'version' => ''
                                   ]
                               ]
                           ]
                       )
                )
            ]
        );
        $handler = $this->getNewMetadataHandler($stack->client);
        $result = $handler->getMetadata();
        $this->assertInstanceOf(\Dapr\Client\MetadataResponse::class, $result);
        $this->assertEquals('demo-actor', $result->id);
        $this->assertCount(1, $result->actors);
        $this->assertSame('DemoActor', $result->actors[0]->type);
        $this->assertSame(1, $result->actors[0]->count);
        $this->assertSame(['cliPID' => '12301823', 'appCommand' => 'uvicorn --port 3000 demo_actor_service:app'], $result->extended);
        $this->assertCount(1, $result->components);
        $this->assertSame('pubsub', $result->components[0]->name);
        $this->assertSame('pubsub.redis', $result->components[0]->type);
    }
}
