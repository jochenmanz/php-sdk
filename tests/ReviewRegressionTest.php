<?php

use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Helpers\Hydrator;
use Dapr\PubSub\CloudEvent;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class ReviewRegressionTest extends DaprTests
{
    public function testZeroTokenRequiresMatchingHeader(): void
    {
        $previous = getenv('APP_API_TOKEN');
        try {
            putenv('APP_API_TOKEN=0');
            $auth = new \Dapr\Middleware\Defaults\TokenAuth();
            foreach ([[], ['dapr-api-token' => 'wrong']] as $headers) {
                try {
                    $auth->request(new \GuzzleHttp\Psr7\Request('POST', '/', $headers));
                    self::fail('Expected unauthorized request');
                } catch (\Dapr\exceptions\Http\Unauthorized) {
                    self::assertTrue(true);
                }
            }
            $request = new \GuzzleHttp\Psr7\Request('POST', '/', ['dapr-api-token' => '0']);
            self::assertSame($request, $auth->request($request));
        } finally {
            putenv($previous === false ? 'APP_API_TOKEN' : 'APP_API_TOKEN=' . $previous);
        }
    }

    public function testInvalidEventSerializationThrowsLogicException(): void
    {
        $event = new CloudEvent();
        $event->id = '';
        $event->source = 'app';
        $event->type = 'test';
        $this->expectException(LogicException::class);
        $event->jsonSerialize();
    }

    public function testBulkKeysRetainLookupIdentity(): void
    {
        $stack = $this->getHttpClientStack([new Response(
            200,
            body: '[{"key":"123","data":null,"etag":"e"},{"key":"name"}]',
        )]);
        $result = new StateHandler($stack->client, new PromiseHandler())->getBulkState('store', ['123', 'name']);
        self::assertSame(['value' => null, 'etag' => 'e', 'found' => true], $result['123']);
        self::assertSame(['value' => null, 'etag' => null, 'found' => false], $result['name']);
    }

    public function testInvocationPreservesJsonValues(): void
    {
        foreach ([false, '', null] as $value) {
            $stack = $this->getHttpClientStack([new Response(200)]);
            new InvokeHandler($stack->client, new PromiseHandler())
                ->invokeMethodAsync('POST', new AppId('app'), 'method', $value)
                ->wait();
            self::assertSame(
                $value === null ? '' : json_encode($value),
                (string) $stack->history[0]['request']->getBody(),
            );
        }
    }

    public function testUnknownHydrationTargetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Hydrator::hydrate('MisspelledResponseClass', []);
    }

    public function testEmptyRequiredEventAttributeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CloudEvent::fromArray(['specversion' => '1.0', 'id' => '', 'source' => 'app', 'type' => 'test']);
    }
}
