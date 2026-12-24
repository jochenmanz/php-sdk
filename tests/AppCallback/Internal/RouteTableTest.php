<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\Internal\CallbackRoute;
use Dapr\AppCallback\Internal\RouteTable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RouteTableTest extends TestCase
{
    public function testLiteralRouteWinsOverTemplateRegisteredFirst(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/job/{name}'), self::target());
        $table->add(new CallbackRoute(['GET'], '/job/special'), self::target());

        self::assertSame([], $table->match('GET', '/job/special')?->parameters);
        self::assertSame(['name' => 'other'], $table->match('GET', '/job/other')?->parameters);
    }

    public function testMoreLiteralSegmentsToTheLeftWin(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/a/{x}/c'), self::target());
        $table->add(new CallbackRoute(['GET'], '/a/b/{y}'), self::target());

        self::assertSame(['y' => 'c'], $table->match('GET', '/a/b/c')?->parameters);
    }

    public function testPathParametersAreDecodedExactlyOnce(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/actors/{type}/{id}'), self::target());

        $match = $table->match('GET', '/actors/T/a%2Fb%20c%2541');

        self::assertSame(['type' => 'T', 'id' => 'a/b c%41'], $match?->parameters);
    }

    public function testMatchingIsExact(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/healthz'), self::target());
        $table->add(new CallbackRoute(['GET'], '/jobs/{name}'), self::target());

        self::assertNull($table->match('GET', '/healthz/'));
        self::assertNull($table->match('GET', '/healthz/extra'));
        self::assertNull($table->match('GET', '/jobs/'));
        self::assertNull($table->match('GET', '/jobs//x'));
        self::assertNull($table->match('GET', 'healthz'));
        self::assertNull($table->match('GET', '/Healthz'));
    }

    public function testLiteralSegmentsMatchWhetherOrNotThePathIsPercentEncoded(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['POST'], '/dapr/pubsub/pubsub/test%3Aencoded'), self::target());
        $table->add(new CallbackRoute(['POST'], '/dapr/pubsub/pubsub/plain:colon'), self::target());

        self::assertNotNull($table->match('POST', '/dapr/pubsub/pubsub/test%3Aencoded'));
        self::assertNotNull($table->match('POST', '/dapr/pubsub/pubsub/test%3aencoded'));
        self::assertNotNull($table->match('POST', '/dapr/pubsub/pubsub/test:encoded'));
        self::assertNotNull($table->match('POST', '/dapr/pubsub/pubsub/plain%3Acolon'));
        self::assertSame(['POST'], $table->allowedMethods('/dapr/pubsub/pubsub/test:encoded'));
        self::assertNull($table->match('POST', '/dapr/pubsub/pubsub/test%253Aencoded'));
        self::assertNull($table->match('POST', '/dapr/pubsub/pubsub/test:encoded/'));
    }

    public function testEncodedAndDecodedSpellingsOfOneLiteralPathCollide(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['POST'], '/topics/a%3Ab'), self::target());

        $this->expectException(InvalidArgumentException::class);

        $table->add(new CallbackRoute(['POST'], '/topics/a:b'), self::target());
    }

    public function testMethodMismatchDoesNotMatchButReportsTheAllowedMethods(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/orders/{id}'), self::target());
        $table->add(new CallbackRoute(['POST', 'PUT'], '/orders/new'), self::target());

        self::assertNull($table->match('DELETE', '/orders/new'));
        self::assertEqualsCanonicalizing(['GET', 'POST', 'PUT'], $table->allowedMethods('/orders/new'));
        self::assertSame([], $table->allowedMethods('/nothing/here'));
    }

    public function testTemplateWithTheRightMethodWinsOverLiteralWithTheWrongOne(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['POST'], '/orders/new'), self::target());
        $table->add(new CallbackRoute(['GET'], '/orders/{id}'), self::target());

        self::assertSame(['id' => 'new'], $table->match('GET', '/orders/new')?->parameters);
    }

    public function testRootPathCanBeRegistered(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/'), self::target());

        self::assertNotNull($table->match('GET', '/'));
        self::assertNotNull($table->match('GET', ''));
        self::assertNull($table->match('GET', '/x'));
    }

    public function testDuplicateMethodAndPathThrows(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET', 'POST'], '/orders/{id}'), self::target());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('POST /orders/{key}');

        $table->add(new CallbackRoute(['POST'], '/orders/{key}'), self::target());
    }

    public function testSamePathWithAnotherMethodIsAllowed(): void
    {
        $table = new RouteTable();
        $table->add(new CallbackRoute(['GET'], '/orders'), self::target());
        $table->add(new CallbackRoute(['POST'], '/orders'), self::target());

        self::assertCount(2, $table->routes());
    }

    #[DataProvider('reservedPaths')]
    public function testUserRouteOnReservedPathThrows(string $path): void
    {
        $table = new RouteTable();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');

        $table->addUserRoute(new CallbackRoute(['POST'], $path), self::target());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedPaths(): iterable
    {
        yield 'config' => ['/dapr/config'];
        yield 'subscribe' => ['/dapr/subscribe'];
        yield 'health' => ['/healthz'];
        yield 'actor method' => ['/actors/{type}/{id}/method/{name}'];
        yield 'actor prefix' => ['/actors/anything'];
        yield 'job' => ['/job/{name}'];
        yield 'percent-encoded job' => ['/%6Aob/invoice'];
        yield 'percent-encoded health' => ['/%68ealthz'];
        yield 'percent-encoded actor prefix' => ['/%61ctors/anything'];
    }

    public function testUserRouteOutsideTheReservedPathsIsAccepted(): void
    {
        $table = new RouteTable();
        $table->addUserRoute(new CallbackRoute(['POST'], '/dapr/pubsub/{pubsub}/{topic}'), self::target());
        $table->addUserRoute(new CallbackRoute(['POST', 'OPTIONS'], '/cron'), self::target());

        self::assertNotNull($table->match('POST', '/dapr/pubsub/p/t'));
    }

    #[DataProvider('malformedTemplates')]
    public function testMalformedTemplateThrows(array $methods, string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RouteTable()->add(new CallbackRoute($methods, $path), self::target());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function malformedTemplates(): iterable
    {
        yield 'no leading slash' => [['GET'], 'orders'];
        yield 'trailing slash' => [['GET'], '/orders/'];
        yield 'partial placeholder' => [['GET'], '/orders/id-{id}'];
        yield 'empty placeholder' => [['GET'], '/orders/{}'];
        yield 'no methods' => [[], '/orders'];
    }

    private static function target(): Closure
    {
        return static fn(): Response => new Response();
    }
}
