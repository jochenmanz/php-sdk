<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which registration serves a request, and which registrations are refused.
 */
final class RoutingTest extends CallbackTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function served(): iterable
    {
        yield 'a literal path before a placeholder' => ['GET', '/orders/new', 'orders/new []'];
        yield 'a placeholder, decoded once' => ['GET', '/orders/a%2Fb%2541', 'orders/{id} {"id":"a\/b%41"}'];
        yield 'more literals to the left' => ['GET', '/a/b/c', 'a/b/{y} {"y":"c"}'];
        yield 'the method decides between two paths' => ['POST', '/orders/new', 'orders/{id} {"id":"new"}'];
        yield 'a query does not matter' => ['GET', '/orders/new?page=2', 'orders/new []'];
    }

    #[DataProvider('served')]
    public function testTheMostSpecificRegistrationServesARequest(string $method, string $target, string $expected): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            foreach (['orders/{id}' => ['get', 'Post'], 'orders/new' => ['GET'], 'a/{x}/c' => ['GET'], 'a/b/{y}' => ['GET']] as $path => $methods) {
                $b->invocation(
                    $path,
                    static fn(InvocationEvent $event): string => $path . ' ' . json_encode($event->parameters),
                    $methods,
                );
            }
        });

        $response = $handler->handle($this->request($method, $target));

        self::assertSame($expected, json_decode((string) $response->getBody()));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function unserved(): iterable
    {
        yield 'unknown path' => ['GET', '/nothing/here', 404, 'ERR_NOT_FOUND'];
        yield 'trailing slash' => ['GET', '/healthz/', 404, 'ERR_NOT_FOUND'];
        yield 'other case' => ['GET', '/Healthz', 404, 'ERR_NOT_FOUND'];
        yield 'empty placeholder' => ['POST', '/job/', 404, 'ERR_NOT_FOUND'];
        yield 'other method' => ['POST', '/healthz', 405, 'ERR_METHOD_NOT_ALLOWED'];
    }

    #[DataProvider('unserved')]
    public function testARequestThatNothingServesIsRefused(string $method, string $path, int $status, string $code): void
    {
        $response = $this->handler()->handle($this->request($method, $path));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame($code, $this->json($response)['errorCode']);
        self::assertSame($status === 405 ? 'GET' : '', $response->getHeaderLine('Allow'));
    }

    public function testATopicNameWithAColonIsServedEncodedOrNot(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 'a:b'), $topic));

        foreach (['a:b', 'a%3Ab', 'a%3ab'] as $name) {
            $handler->handle($this->request('POST', "/dapr/pubsub/ps/{$name}", self::cloudEvent()));
        }

        self::assertCount(3, $topic->events);
    }

    /** @return iterable<string, array{Closure(DaprAppBuilder, Closure): mixed, string}> */
    public static function unusableRegistrations(): iterable
    {
        $reserved = 'is reserved';
        $taken = 'already registered';
        $invalid = 'invalid segment';
        yield 'actor config' => [static fn($b, $h) => $b->topic(new Subscription('ps', 't', '/dapr/config'), $h), $reserved];
        yield 'discovery' => [static fn($b, $h) => $b->topic(new Subscription('ps', 't', '/dapr/subscribe'), $h), $reserved];
        yield 'health' => [static fn($b, $h) => $b->binding('health', $h, 'healthz'), $reserved];
        yield 'an actor' => [static fn($b, $h) => $b->invocation('actors/T/1', $h), $reserved];
        yield 'an encoded job' => [static fn($b, $h) => $b->invocation('%6Aob/nightly', $h), $reserved];
        yield 'two topics' => [
            static fn($b, $h) => $b->topic(new Subscription('ps', 'a', '/x'), $h)->topic(new Subscription('ps', 'b', '/x'), $h),
            $taken,
        ];
        yield 'a topic and a binding' => [
            static fn($b, $h) => $b->topic(new Subscription('ps', 'a', '/x%3Ay'), $h)->binding('b', $h, 'x:y'),
            $taken,
        ];
        yield 'the same path with other placeholders' => [
            static fn($b, $h) => $b->invocation('orders/{id}', $h)->invocation('orders/{key}', $h),
            $taken,
        ];
        yield 'two handlers of a job' => [static fn($b, $h) => $b->job('nightly', $h)->job('nightly', $h), 'nightly'];
        yield 'two handlers of any job' => [static fn($b, $h) => $b->anyJob($h)->anyJob($h), $taken];
        yield 'trailing slash' => [static fn($b, $h) => $b->invocation('orders/', $h), $invalid];
        yield 'part of a segment as a placeholder' => [static fn($b, $h) => $b->invocation('orders/id-{id}', $h), $invalid];
        yield 'no HTTP method' => [static fn($b, $h) => $b->invocation('orders', $h, []), 'at least one HTTP method'];
    }

    /** @param Closure(DaprAppBuilder, Closure): mixed $register */
    #[DataProvider('unusableRegistrations')]
    public function testARegistrationThatCannotBeServedIsRefusedAtTheLatestWhenTheHandlerIsBuilt(Closure $register, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $register(new DaprAppBuilder(), static fn(): null => null)->build();
    }
}
