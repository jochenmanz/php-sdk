<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorReference;
use Dapr\Client\DaprClient;
use Dapr\Tests\Fixtures\Actors\IFullActor;
use Dapr\Tests\Fixtures\Actors\ITestActor;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    public function two(string $first, string $second): void;

    public function variadic(string ...$names): void;

    public function optional(?string $name = 'x'): ?array;

    public function untyped($value);

    public function fails(): never;

    public function mixture(\ArrayObject $values): (\Countable&\Traversable)|self|null;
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
}

final class ActorProxyTest extends TestCase
{
    public function testACallOfTheInterfaceBecomesARequestAndItsAnswerTheResult(): void
    {
        $transport = new MockTransport([new Response(200, body: '["ok"]')]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(ITestActor::class, 'id-1', 'TestActor');

        self::assertInstanceOf(ITestActor::class, $proxy);
        self::assertSame(['ok'], $proxy->aFunction(['foo' => 'bar']));
        $request = $transport->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1.0/actors/TestActor/id-1/method/aFunction', $request->getUri()->getPath());
        self::assertSame('{"foo":"bar"}', (string) $request->getBody());
    }

    public function testEverySignatureOfAnInterfaceCanBeCalled(): void
    {
        $transport = new MockTransport([
            ...array_map(static fn(): Response => new Response(200, body: '[1]'), range(1, 5)),
            new Response(200, body: 'null'),
        ]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(ProxyShapes::class, 'i', 'T');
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

        self::assertNull($proxy->mixture(new \ArrayObject()));

        self::assertSame(
            ['byReferenceParameter["v"]', 'optionalnull', 'optional"given"', 'untyped{"x":1}', 'failsnull', 'mixture{}'],
            array_map(
                static fn(array $call): string => (
                    basename($call['request']->getUri()->getPath()) . $call['request']->getBody()
                ),
                $transport->history,
            ),
        );
        $this->expectException(\BadMethodCallException::class);
        $proxy::make();
    }

    public function testAnEmptyAnswerToAnActorCallIsNull(): void
    {
        $transport = new MockTransport([new Response(200), new Response(204)]);
        $handler = DaprClient::over($transport)->actor;
        $actor = new ActorReference('id', 'GoActor');

        self::assertNull($handler->invoke($actor, 'reset', ['x' => 1]));
        self::assertNull($handler->invoke($actor, 'touch'));
    }

    public function testAnswersAreConvertedToTheDeclaredEnumOrDate(): void
    {
        $transport = new MockTransport([
            new Response(200, body: '"ready"'),
            new Response(200, body: '"2026-01-02T03:04:05+00:00"'),
        ]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(
            ActorTestTypedApi::class,
            'id-1',
            'Typed',
        );

        self::assertSame(ActorTestStage::Ready, $proxy->stage());
        self::assertSame('2026-01-02', $proxy->since()->format('Y-m-d'));
    }

    public function testTheMethodsOfEveryActorAnswerLocallyOrAreRefused(): void
    {
        $transport = new MockTransport([new Response(200, body: '3'), new Response(200, body: 'null')]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(IFullActor::class, 'id-1', 'Full');

        self::assertSame('id-1', $proxy->getId());
        self::assertSame('Full', $proxy->getType());
        self::assertSame(3, $proxy->count(2));
        self::assertSame('2', (string) $transport->history[0]['request']->getBody());
        $proxy->reset();
        self::assertSame('/v1.0/actors/Full/id-1/method/reset', $transport->history[1]['request']->getUri()->getPath());

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('onActivation() is called by the actor runtime');
        $proxy->onActivation();
    }

    public function testTheActorTypeDefaultsToTheInterfaceName(): void
    {
        $transport = new MockTransport([new Response(200, body: '3')]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(IFullActor::class, 'id-1');

        self::assertSame('FullActor', $proxy->getType());
        $proxy->count(1);
        self::assertSame('/v1.0/actors/FullActor/id-1/method/count', $transport->history[0]['request']->getUri()->getPath());
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(StopwatchInterface::class, 'id-1');
        self::assertSame('Stopwatch', $proxy->getType());
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unusableInterfaces(): iterable
    {
        yield 'class' => [\stdClass::class, 'it is not an interface'];
        yield 'method that the proxy has itself' => [ProxyCollidingName::class, 'invokeRemote()'];
        yield 'method of every actor with another signature' => [ProxyOtherSignature::class, 'init()'];
    }

    #[DataProvider('unusableInterfaces')]
    public function testAnInterfaceThatNoProxyCanImplementIsRefused(string $interface, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        new ActorProxy(DaprClient::over(new MockTransport())->actor)->get($interface, 'id-1', 'T');
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function methodsWithSeveralArguments(): iterable
    {
        yield 'two parameters' => [ProxyShapes::class, 'two'];
        yield 'variadic' => [ProxyShapes::class, 'variadic'];
    }

    #[DataProvider('methodsWithSeveralArguments')]
    public function testACallWithSeveralArgumentsIsRefused(string $interface, string $method): void
    {
        $proxy = new ActorProxy(DaprClient::over(new MockTransport())->actor)->get(
            $interface,
            'i',
            'T',
        );

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('support only one argument');
        $proxy->{$method}('first', 'second');
    }

    public function testAnAnswerOfAnotherTypeThanTheMethodDeclaresIsRefusedNotConverted(): void
    {
        $transport = new MockTransport([new Response(200, body: '"5"')]);
        $proxy = new ActorProxy(DaprClient::over($transport)->actor)->get(PlainNames::class, 'a', 'T');

        $this->expectException(\TypeError::class);
        $proxy->result();
    }
}
