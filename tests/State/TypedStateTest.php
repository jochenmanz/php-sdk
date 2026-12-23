<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\State\StateManager;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

final class TypedStateTest extends DaprTests
{
    public function testLoadIntRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'count', 'data' => 42, 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame(42, $state->count);
        $this->assertIsInt($state->count);
    }

    public function testLoadBoolRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'flag', 'data' => true, 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertTrue($state->flag);
        $this->assertIsBool($state->flag);
    }

    public function testLoadArrayRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'items', 'data' => [1, 2, 'three'], 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame([1, 2, 'three'], $state->items);
        $this->assertIsArray($state->items);
    }

    public function testLoadObjectRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'obj', 'data' => ['foo' => 'bar'], 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertInstanceOf(\Dapr\Tests\Fixtures\TestObj::class, $state->obj);
        $this->assertSame('bar', $state->obj->foo);
    }

    public function testLoadMixedTypesRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'count', 'data' => 99, 'etag' => '1'],
                            ['key' => 'flag', 'data' => false, 'etag' => '2'],
                            ['key' => 'items', 'data' => ['a', 'b'], 'etag' => '3'],
                            ['key' => 'obj', 'data' => ['foo' => 'baz'], 'etag' => '4'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame(99, $state->count);
        $this->assertIsInt($state->count);
        $this->assertFalse($state->flag);
        $this->assertIsBool($state->flag);
        $this->assertSame(['a', 'b'], $state->items);
        $this->assertIsArray($state->items);
        $this->assertInstanceOf(\Dapr\Tests\Fixtures\TestObj::class, $state->obj);
        $this->assertSame('baz', $state->obj->foo);
    }
}
