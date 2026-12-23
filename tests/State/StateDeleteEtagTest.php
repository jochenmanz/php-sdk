<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

class StateDeleteEtagTest extends DaprTests
{
    public function testTransactionDeleteWithEtagSendsFirstWriteEvenWhenLastWriteIsRequested(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->transaction('store', [
            'op' => new DeleteTransactionRequest('k', 'etag-1', [], Consistency::EventualLastWrite),
        ]);

        $body = json_decode((string) $stack->history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('first-write', $body['operations'][0]['request']['options']['concurrency'] ?? null);
    }

    public function testDeleteWithEtagSendsFirstWriteEvenWhenLastWriteIsRequested(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->delete('store', new DeleteTransactionRequest('k', 'etag-1', [], Consistency::EventualLastWrite));

        $request = $stack->history[0]['request'];
        $this->assertRequestHasHeaders(['If-Match' => 'etag-1'], $request);
        self::assertStringContainsString('concurrency=first-write', $request->getUri()->getQuery());
    }
}
