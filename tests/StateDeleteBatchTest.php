<?php

declare(strict_types=1);

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\EtagConflict;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * `StateHandler::delete()` sends its keys in parallel. The batch must act as one unit: when it is cancelled, or one
 * member fails, no member is left running.
 */
final class StateDeleteBatchTest extends TestCase
{
    /** @var array<string, Promise> the DELETE requests the server has received and not answered, by key */
    private array $open = [];
    /** @var list<string> */
    private array $cancelled = [];

    public function testCancellingTheBatchCancelsEveryPendingDelete(): void
    {
        $batch = $this->state()->deleteAsync('s', 'a', 'b');
        self::assertCount(2, $this->open);

        $batch->cancel();

        self::assertEqualsCanonicalizing(['a', 'b'], $this->cancelled);
    }

    public function testAFailingMemberCancelsTheOthers(): void
    {
        $batch = $this->state()->deleteAsync('s', 'a', new DeleteTransactionRequest('b', 'stale'));
        $this->open['b']->resolve(new Response(409, [], '{"errorCode":"ERR_STATE_CONFLICT","message":"etag"}'));

        \GuzzleHttp\Promise\Utils::queue()->run();

        try {
            $batch->wait();
            self::fail('the conflict must be rethrown');
        } catch (EtagConflict) {
        }

        self::assertSame(['a'], $this->cancelled);
    }

    public function testAnInvalidEtagOnALaterMemberSendsNothing(): void
    {
        try {
            $this->state()->deleteAsync('s', 'a', new DeleteTransactionRequest('b', "bad\r\nvalue"));
            self::fail('the invalid ETag must be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->open, 'the first delete was never dispatched');
    }

    private function state(): StateHandler
    {
        $handler = function (RequestInterface $request): PromiseInterface {
            $key = rawurldecode(basename($request->getUri()->getPath()));
            $promise = new Promise(null, function () use ($key): void {
                $this->cancelled[] = $key;
            });
            $this->open[$key] = $promise;

            return $promise;
        };

        return new StateHandler(new GuzzleTransport(new Client(['handler' => HandlerStack::create($handler)])));
    }
}
