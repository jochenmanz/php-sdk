<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\State\StateManager;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\TestState;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;

/**
 * A `TransactionalState` and `StateManager::saveObject()` share the ETags of an object.
 */
final class StateSpentEtagTest extends DaprTests
{
    private MockedHttpClientContainer $stack;
    private StateManager $manager;
    private TestState $state;

    #[\Override]
    public function setUp(): void
    {
        $this->stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                ['key' => 'p_with_initial', 'data' => 'initial', 'etag' => 'e1'],
                ['key' => 'p_complex', 'data' => ['foo' => 'old'], 'etag' => 'e2'],
            ])),
            new Response(204),
            new Response(204),
        ]);
        $this->manager = new StateManager($this->getNewStateHandler($this->stack->client));
        $this->state = new TestState($this->manager, new NullLogger());
        $this->state->begin(prefix: 'p_');
    }

    public function testACommitSendsTheEtagsAndASaveAfterItIsRefused(): void
    {
        $this->state->with_initial = 'changed';
        unset($this->state->complex);
        $this->state->commit();

        $options = ['consistency' => 'eventual', 'concurrency' => 'first-write'];
        self::assertSame(['operations' => [
            ['operation' => 'upsert', 'request' => ['key' => 'p_with_initial', 'value' => 'changed', 'etag' => 'e1', 'options' => $options]],
            ['operation' => 'delete', 'request' => ['key' => 'p_complex', 'etag' => 'e2', 'options' => $options]],
        ]], json_decode((string) $this->stack->history[1]['request']->getBody(), true));

        try {
            $this->manager->saveObject($this->state, 'p_');
            self::fail('The commit has used the ETags');
        } catch (IllegalStateTransition) {
            self::assertCount(2, $this->stack->history, 'The save must not reach the sidecar');
        }
    }

    public function testACommitWithoutEtagsLeavesThemToALaterSave(): void
    {
        $this->state->without_initial = 'created';
        $this->state->commit();

        $this->manager->saveObject($this->state, 'p_');

        $saved = json_decode((string) $this->stack->history[2]['request']->getBody(), true);
        self::assertSame(['p_with_initial' => 'e1', 'p_complex' => 'e2'], array_column($saved, 'etag', 'key'));
    }
}
