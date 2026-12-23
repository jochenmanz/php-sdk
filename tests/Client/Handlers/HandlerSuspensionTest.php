<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\BindingRequest;
use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\VectorHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Tests\Mocks\VirtualSidecar;
use DateInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
                new \Dapr\Client\AppId('orders'),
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
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->invoke(
                'POST',
                new ActorReference('id', 'Type'),
                'method',
            ),
        ];
        yield 'actor get state' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->getState(
                new ActorReference('id', 'Type'),
                'key',
            ),
        ];
        yield 'actor create reminder' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler(
                $sidecar,
            )->createReminder(new ActorReference('id', 'Type'), new Reminder('r', new DateInterval('PT1S'), [])),
        ];
        yield 'actor delete timer' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ActorHandler($sidecar)->deleteTimer(
                new ActorReference('id', 'Type'),
                't',
            ),
        ];
        yield 'sidecar health' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SidecarHandler($sidecar)->isHealthy(),
        ];
        yield 'sidecar shutdown' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new SidecarHandler($sidecar)->shutdown(),
        ];
        yield 'workflow schedule' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler(
                $sidecar,
            )->schedule('wf', ['a' => 1]),
        ];
        yield 'workflow state' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler(
                $sidecar,
            )->getState('wf'),
        ];
        yield 'workflow terminate' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler(
                $sidecar,
            )->terminate('wf'),
        ];
        yield 'workflow suspend' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler(
                $sidecar,
            )->suspend('wf'),
        ];
        yield 'workflow resume' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler($sidecar)->resume(
                'wf',
            ),
        ];
        yield 'workflow purge' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler($sidecar)->purge(
                'wf',
            ),
        ];
        yield 'workflow raise event' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new WorkflowHandler($sidecar)->raiseEvent(
                'wf',
                'approved',
            ),
        ];
        yield 'lock' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new LockHandler($sidecar)->lock(
                'locks',
                'resource',
                'owner',
                30,
            ),
        ];
        yield 'unlock' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new LockHandler($sidecar)->unlock(
                'locks',
                'resource',
                'owner',
            ),
        ];
        yield 'configuration get' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ConfigurationHandler(
                $sidecar,
            )->get('config', ['key']),
        ];
        yield 'configuration register' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ConfigurationHandler(
                $sidecar,
            )->register('config', ['key']),
        ];
        yield 'configuration unsubscribe' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new ConfigurationHandler(
                $sidecar,
            )->unsubscribe('config', 'sub-1'),
        ];
        yield 'pubsub publish' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new PubSubHandler($sidecar)->publish(
                'pubsub',
                'topic',
                ['a' => 1],
            ),
        ];
        yield 'pubsub publish bulk' => [
            static fn(VirtualSidecar $sidecar): Closure => static fn() => new PubSubHandler($sidecar)->publishBulk(
                'pubsub',
                'topic',
                [['a' => 1]],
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

        self::assertSame(3, $sidecar->now, 'Two 3-tick calls should finish in 3 ticks, not 6');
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
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->cancelled, 'Pending call should be cancelled');
        self::assertSame(1, $sidecar->now, 'Group should not wait for cancelled call');
        self::assertSame(0, Scheduler::get()->liveTasks());
    }
}
