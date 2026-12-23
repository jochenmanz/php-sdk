<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Internal;

use Dapr\Client\DaprHttpClient;
use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Internal\Scheduler;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;

/**
 * The HTTP client polls an SDK-owned cURL handle only where ext-curl exists (it is a `suggest`, not a requirement);
 * without it Guzzle picks its own handler and the retry and logging middleware stay.
 */
final class HandlerStacksTest extends TestCase
{
    public function testWithoutCurlGuzzlePicksItsHandlerAndNothingIsPolled(): void
    {
        $before = $this->tickers();

        $stack = HandlerStacks::unpolled(logger: new NullLogger(), retries: 2);

        self::assertSame($before, $this->tickers(), 'No cURL handle should be attached to the scheduler');
        self::assertTrue($this->hasMiddleware($stack, 'dapr_log'));
        self::assertTrue($this->hasMiddleware($stack, 'dapr_retry'));
    }

    public function testWithCurlTheSchedulerPollsTheHandleAndTheMiddlewareStays(): void
    {
        $before = $this->tickers();

        $stack = HandlerStacks::polled(logger: new NullLogger(), retries: 2, selectTimeout: 0.02);

        self::assertSame($before + 1, $this->tickers());
        self::assertTrue($this->hasMiddleware($stack, 'dapr_log'));
        self::assertTrue($this->hasMiddleware($stack, 'dapr_retry'));
    }

    public function testOnlyTheSdksOwnClientsAreReportedAsPolled(): void
    {
        // The public factories poll exactly where ext-curl exists: this holds with and without the extension
        self::assertSame(HandlerStacks::curlUsable(), new GuzzleTransport(DaprHttpClient::sidecar(3500))->isPolled());
        self::assertSame(
            HandlerStacks::curlUsable(),
            new GuzzleTransport(DaprHttpClient::fromEnvironment())->isPolled(),
        );
        self::assertFalse(
            new GuzzleTransport(new Client())->isPolled(),
            'Caller-supplied Guzzle client must not be polled',
        );
    }

    private function hasMiddleware(HandlerStack $stack, string $name): bool
    {
        try {
            $stack->before($name, static fn(callable $next): callable => $next);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    private function tickers(): int
    {
        return count(new ReflectionProperty(Scheduler::class, 'tickers')->getValue(Scheduler::get()));
    }
}
