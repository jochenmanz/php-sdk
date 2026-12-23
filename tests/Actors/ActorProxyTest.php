<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use Dapr\Tests\Fixtures\Actors\IFullActor;
use Dapr\Tests\Fixtures\Actors\IMultiArgumentActor;
use Dapr\Tests\Fixtures\Actors\ITestActor;
use GuzzleHttp\Psr7\Response;
use Dapr\Tests\DaprTests;

interface INoArgumentPostActor
{
    #[\Dapr\Actors\Attributes\Post]
    public function write(): int;
}

enum ActorTestStage: string
{
    case Ready = 'ready';
}

interface ActorTestTypedApi
{
    public function stage(): ActorTestStage;

    public function since(): \DateTimeInterface;

    public function tag(string ...$tags): void;
}

interface PlainNames
{
    public function result(): int;

    public function httpMethod(string $name): string;
}

final class ActorProxyTest extends DaprTests
{
    public function testActorProxyImplementsTheInterface(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        self::assertInstanceOf(ITestActor::class, $proxy);
        $typed = static fn(ITestActor $actor): array => $actor->aFunction(['foo' => 'bar']);
        self::assertSame(['ok'], $typed($proxy));
        self::assertSame(
            \get_class($proxy),
            \get_class(new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
                ITestActor::class,
                'id-2',
                'TestActor',
            )),
        );
    }

    public function testAnEmptyAnswerToAnActorCallIsNull(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new ActorReference('id', 'GoActor');

        self::assertNull($handler->invoke('POST', $actor, 'reset', ['x' => 1]));
        self::assertNull($handler->invoke('GET', $actor, 'touch'));
    }

    public function testActorProxyHydratesABackedEnumAndRefusesAVariadicCall(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '"ready"'),
            new Response(200, body: '"2026-01-02T03:04:05+00:00"'),
        ]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            ActorTestTypedApi::class,
            'id-1',
            'Typed',
        );

        self::assertSame(ActorTestStage::Ready, $proxy->stage());
        self::assertSame('2026-01-02', $proxy->since()->format('Y-m-d'));
        $this->expectException(\BadMethodCallException::class);
        $proxy->tag('a', 'b');
    }

    public function testActorProxyImplementsActorInterfaces(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '3'), new Response(200, body: 'null')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            IFullActor::class,
            'id-1',
            'Full',
        );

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
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(IFullActor::class, 'id-1');

        self::assertSame('FullActor', $proxy->getType());
        $proxy->count(1);
        $this->assertRequestUri('/v1.0/actors/FullActor/id-1/method/count', $stack->history[0]['request']);
    }

    public function testActorProxyRejectsAClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('it is not an interface');
        new \Dapr\Actors\ActorProxy($this->getNewActorHandler($this->getHttpClientStack([])->client))->get(
            ActorClass::class,
            'id-1',
            'TestActor',
        );
    }

    public function testActorProxyInvokesRemoteMethod(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $this->assertSame(['ok'], $proxy->aFunction(['foo' => 'bar']));

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TestActor/id-1/method/aFunction', $request);
        $this->assertRequestBody('{"foo":"bar"}', $request);
    }

    public function testActorProxyUsesGetWithoutArguments(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: 'null')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $proxy->emptyFunc();

        $this->assertRequestMethod('GET', $stack->history[0]['request']);
    }

    public function testActorProxyUsesPostForAnnotatedNoArgumentMutator(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '1')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            INoArgumentPostActor::class,
            'id-1',
            'TestActor',
        );

        self::assertSame(1, $proxy->write());
        $this->assertRequestMethod('POST', $stack->history[0]['request']);
    }

    public function testActorProxyRejectsUnknownMethod(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $this->expectException(\BadMethodCallException::class);
        $proxy->notOnInterface();
    }

    public function testActorProxyRejectsMethodsWithMultipleArguments(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            IMultiArgumentActor::class,
            'id-1',
            'TestActor',
        );

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Dapr actor calls support only one argument');
        $proxy->withTwoArguments('first', 'second');
    }

    public function testMethodsNamedLikeInternalsOfTheProxyReachTheActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '5'), new Response(200, body: '"PUT"')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(PlainNames::class, 'a', 'T');

        self::assertSame(5, $proxy->result());
        self::assertSame('PUT', $proxy->httpMethod('update'));
        $this->assertRequestUri('/v1.0/actors/T/a/method/httpMethod', $stack->history[1]['request']);
        $this->assertRequestBody('"update"', $stack->history[1]['request']);
    }

    public function testAnAnswerOfAnotherTypeThanTheMethodDeclaresIsRefusedNotConverted(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '"5"')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(PlainNames::class, 'a', 'T');

        $this->expectException(\TypeError::class);
        $proxy->result();
    }
}
