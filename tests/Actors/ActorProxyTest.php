<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorReference;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use Dapr\Tests\Fixtures\Actors\IFullActor;
use Dapr\Tests\Fixtures\Actors\IMultiArgumentActor;
use Dapr\Tests\Fixtures\Actors\ITestActor;
use GuzzleHttp\Psr7\Response;
use Dapr\Tests\DaprTests;
use PHPUnit\Framework\Attributes\DataProvider;

enum ActorTestStage: string
{
    case Ready = 'ready';
}

interface ActorTestTypedApi
{
    public function stage(): ActorTestStage;

    public function since(): \DateTimeInterface;
}

interface StopwatchInterface
{
    public function getType(): string;
}

interface ProxyShapes
{
    public static function make(): self;

    public function byReferenceParameter(array &$values): void;

    public function variadic(string ...$names): void;

    public function optional(?string $name = 'x'): ?array;

    public function untyped($value);

    public function fails(): never;
}

interface ProxyCollidingName
{
    public function invokeRemote(): void;
}

interface ProxyOtherSignature
{
    public function init(): void;
}

interface PlainNames
{
    public function result(): int;

    public function httpMethod(string $name): string;
}

final class ActorProxyTest extends DaprTests
{
    public function testACallOfTheInterfaceBecomesARequestAndItsAnswerTheResult(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(ITestActor::class, 'id-1', 'TestActor');

        self::assertInstanceOf(ITestActor::class, $proxy);
        self::assertSame(['ok'], $proxy->aFunction(['foo' => 'bar']));
        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TestActor/id-1/method/aFunction', $request);
        $this->assertRequestBody('{"foo":"bar"}', $request);
    }

    public function testEverySignatureOfAnInterfaceCanBeCalled(): void
    {
        $stack = $this->getHttpClientStack(array_map(
            static fn(): Response => new Response(200, body: '[1]'),
            range(1, 5),
        ));
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(ProxyShapes::class, 'i', 'T');
        $values = ['v'];

        $proxy->byReferenceParameter($values);
        $proxy->optional();
        $proxy->optional('given');
        self::assertSame([1], $proxy->untyped(['x' => 1]));
        try {
            $proxy->fails();
        } catch (\LogicException $returned) {
            self::assertSame('fails() returned', $returned->getMessage());
        }

        self::assertSame(
            ['byReferenceParameter["v"]', 'optionalnull', 'optional"given"', 'untyped{"x":1}', 'failsnull'],
            array_map(
                static fn(array $call): string => (
                    basename($call['request']->getUri()->getPath()) . $call['request']->getBody()
                ),
                $stack->history,
            ),
        );
        $this->expectException(\BadMethodCallException::class);
        $proxy::make();
    }

    public function testAnEmptyAnswerToAnActorCallIsNull(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new ActorReference('id', 'GoActor');

        self::assertNull($handler->invoke($actor, 'reset', ['x' => 1]));
        self::assertNull($handler->invoke($actor, 'touch'));
    }

    public function testAnswersAreConvertedToTheDeclaredEnumOrDate(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '"ready"'),
            new Response(200, body: '"2026-01-02T03:04:05+00:00"'),
        ]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(
            ActorTestTypedApi::class,
            'id-1',
            'Typed',
        );

        self::assertSame(ActorTestStage::Ready, $proxy->stage());
        self::assertSame('2026-01-02', $proxy->since()->format('Y-m-d'));
    }

    public function testTheMethodsOfEveryActorAnswerLocallyOrAreRefused(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '3'), new Response(200, body: 'null')]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(IFullActor::class, 'id-1', 'Full');

        self::assertSame('id-1', $proxy->getId());
        self::assertSame('Full', $proxy->getType());
        self::assertSame(3, $proxy->count(2));
        $this->assertRequestBody('2', $stack->history[0]['request']);
        $proxy->reset();
        $this->assertRequestUri('/v1.0/actors/Full/id-1/method/reset', $stack->history[1]['request']);

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('onActivation() is called by the actor runtime');
        $proxy->onActivation();
    }

    public function testTheActorTypeDefaultsToTheInterfaceName(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '3')]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(IFullActor::class, 'id-1');

        self::assertSame('FullActor', $proxy->getType());
        $proxy->count(1);
        $this->assertRequestUri('/v1.0/actors/FullActor/id-1/method/count', $stack->history[0]['request']);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(StopwatchInterface::class, 'id-1');
        self::assertSame('Stopwatch', $proxy->getType());
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unusableInterfaces(): iterable
    {
        yield 'class' => [ActorClass::class, 'it is not an interface'];
        yield 'method that the proxy has itself' => [ProxyCollidingName::class, 'invokeRemote()'];
        yield 'method of every actor with another signature' => [ProxyOtherSignature::class, 'init()'];
    }

    #[DataProvider('unusableInterfaces')]
    public function testAnInterfaceThatNoProxyCanImplementIsRefused(string $interface, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        new ActorProxy($this->getNewActorHandler($this->getHttpClientStack([])->client))->get($interface, 'id-1', 'T');
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function methodsWithSeveralArguments(): iterable
    {
        yield 'two parameters' => [IMultiArgumentActor::class, 'withTwoArguments'];
        yield 'variadic' => [ProxyShapes::class, 'variadic'];
    }

    #[DataProvider('methodsWithSeveralArguments')]
    public function testACallWithSeveralArgumentsIsRefused(string $interface, string $method): void
    {
        $proxy = new ActorProxy($this->getNewActorHandler($this->getHttpClientStack([])->client))->get(
            $interface,
            'i',
            'T',
        );

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('support only one argument');
        $proxy->{$method}('first', 'second');
    }

    public function testMethodsNamedLikeInternalsOfTheProxyReachTheActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '5'), new Response(200, body: '"PUT"')]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(PlainNames::class, 'a', 'T');

        self::assertSame(5, $proxy->result());
        self::assertSame('PUT', $proxy->httpMethod('update'));
        $this->assertRequestUri('/v1.0/actors/T/a/method/httpMethod', $stack->history[1]['request']);
        $this->assertRequestBody('"update"', $stack->history[1]['request']);
    }

    public function testAnAnswerOfAnotherTypeThanTheMethodDeclaresIsRefusedNotConverted(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '"5"')]);
        $proxy = new ActorProxy($this->getNewActorHandler($stack->client))->get(PlainNames::class, 'a', 'T');

        $this->expectException(\TypeError::class);
        $proxy->result();
    }
}
