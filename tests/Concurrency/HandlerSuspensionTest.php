<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\BindingRequest;
use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\VectorHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every converted handler suspends its task: two calls of one group wait together, and a failing sibling cancels the
 * call. The sidecar is a polled fake whose answer takes a number of scheduler ticks.
 */
final class HandlerSuspensionTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(VirtualSidecar): Closure}>
     */
    public static function calls(): iterable
    {
        yield 'binding' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BindingHandler(
                $sidecar,
            )->send(new BindingRequest('queue', 'create', 'data')),
        ];
        yield 'metadata get' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new MetadataHandler($sidecar)->get(),
        ];
        yield 'metadata set' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new MetadataHandler($sidecar)->set(
                'key',
                'value',
            ),
        ];
        yield 'secrets get' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SecretsHandler($sidecar)->get(
                'vault',
                'key',
            ),
        ];
        yield 'secrets bulk' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SecretsHandler($sidecar)->getBulk(
                'vault',
            ),
        ];
        yield 'conversation' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ConversationHandler(
                $sidecar,
            )->converse('llm', [ConversationMessage::user('hi')]),
        ];
        yield 'invoke' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new InvokeHandler($sidecar)->invoke(
                'orders',
                'create',
            ),
        ];
        yield 'invoke method' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new InvokeHandler($sidecar)->invokeMethod(
                'GET',
                new Dapr\Client\AppId('orders'),
                'status',
            ),
        ];
        yield 'jobs schedule' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new JobsHandler($sidecar)->schedule(
                'job',
                schedule: '@every 1m',
            ),
        ];
        yield 'jobs delete' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new JobsHandler($sidecar)->delete('job'),
        ];
        yield 'vector delete collection' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new VectorHandler($sidecar)->deleteCollection(
                'store',
                'docs',
            ),
        ];
        yield 'search create index' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SearchHandler($sidecar)->createIndex(
                'store',
                'docs',
            ),
        ];
        yield 'search delete index' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SearchHandler($sidecar)->deleteIndex(
                'store',
                'docs',
            ),
        ];
        yield 'binary store set' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BinaryStoreHandler($sidecar)->set(
                'store',
                'file',
                'bytes',
            ),
        ];
        yield 'binary store get' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BinaryStoreHandler($sidecar)->get(
                'store',
                'file',
            ),
        ];
        yield 'binary store delete' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new BinaryStoreHandler($sidecar)->delete(
                'store',
                'file',
            ),
        ];
        yield 'crypto encrypt' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new CryptoHandler($sidecar)->encrypt(
                'vault',
                'key',
                'data',
                'RSA',
            ),
        ];
        yield 'crypto decrypt' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new CryptoHandler($sidecar)->decrypt(
                'vault',
                'key',
                'data',
            ),
        ];
        yield 'actor invoke' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->invokeActorMethod(
                'POST',
                new ActorReference('id', 'Type'),
                'method',
            ),
        ];
        yield 'actor get state' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->getActorState(
                new ActorReference('id', 'Type'),
                'key',
            ),
        ];
        yield 'actor create reminder' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler(
                $sidecar,
            )->createActorReminder(new ActorReference('id', 'Type'), new Reminder('r', new DateInterval('PT1S'), [])),
        ];
        yield 'actor delete timer' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->deleteActorTimer(
                new ActorReference('id', 'Type'),
                't',
            ),
        ];
    }

    /**
     * @param Closure(VirtualSidecar): Closure $call
     */
    #[DataProvider('calls')]
    public function testTwoConcurrentCallsWaitTogetherNotOneAfterAnother(Closure $call): void
    {
        $sidecar = new VirtualSidecar(defaultLatency: 3);
        Scheduler::get()->attach($sidecar);

        Concurrent::all($call($sidecar), $call($sidecar));

        self::assertSame(3, $sidecar->now, 'two calls of three ticks finish after three ticks, not six');
        self::assertCount(2, $sidecar->requested);
    }

    /**
     * @param Closure(VirtualSidecar): Closure $call
     */
    #[DataProvider('calls')]
    public function testAFailingSiblingCancelsTheCall(Closure $call): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad'], defaultLatency: 9);
        Scheduler::get()->attach($sidecar);

        try {
            Concurrent::all($call($sidecar), static fn() => new StateHandler($sidecar)->get('s', 'bad'));
            self::fail('the failure must be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->cancelled, 'the pending call was aborted');
        self::assertSame(1, $sidecar->now, 'the group did not wait for it');
        self::assertSame(0, Scheduler::get()->liveTasks());
    }
}
