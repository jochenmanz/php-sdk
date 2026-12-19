<?php

declare(strict_types=1);

use Dapr\Exceptions\StaleObjectEtags;
use Dapr\State\StateManager;
use Fixtures\TestState;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * A save that sends a spent ETag must be refused, whatever consistency it was given or defaulted to.
 */
class StateSpentEtagTest extends DaprTests
{
    public function testSecondSaveWithDefaultConsistencyDoesNotResendSpentEtags(): void
    {
        // TestState's store defaults to eventual-last-write, so a save with no consistency still sends its ETags
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => '24']])),
            new Response(204),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->resolve(TestState::class);
        $manager->loadObject($state);

        $manager->saveObject($state);

        try {
            $manager->saveObject($state);
            self::fail('The ETag was spent by the first save and must not be sent again');
        } catch (StaleObjectEtags) {
            self::assertCount(2, $stack->history, 'one load and one save: the second save never reached the sidecar');
        }
    }

    public function testSaveAfterCommitDoesNotResendEtagsTheCommitSpent(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => '24']])),
            new Response(204),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = new TestState($manager, new \Psr\Log\NullLogger());
        $state->begin();
        $state->with_initial = 'changed';
        $state->commit();

        try {
            $manager->saveObject($state);
            self::fail('The commit sent the ETag and spent it, so a later save must not send it again');
        } catch (StaleObjectEtags) {
            self::assertCount(2, $stack->history, 'one load and one commit: the save never reached the sidecar');
        }
    }

    public function testCommitOfUntaggedPropertyDoesNotSpendOtherPropertiesEtags(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => '24']])),
            new Response(204),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = new TestState($manager, new \Psr\Log\NullLogger());
        $state->begin();
        // Only the new, untagged property is written; with_initial's ETag is not sent in the transaction
        $state->without_initial = 'created';
        $state->commit();

        $manager->saveObject($state);

        self::assertCount(3, $stack->history, 'load, untagged commit, and subsequent save all reached the sidecar');
        $saved = json_decode((string) $stack->history[2]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $byKey = array_column($saved, null, 'key');
        self::assertSame('24', $byKey['with_initial']['etag'] ?? null);
    }

    public function testSaveObjectIsRefusedWhileATransactionIsOpenAndTheCommitKeepsItsEtag(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => '24']])),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = new TestState($manager, new \Psr\Log\NullLogger());
        $state->begin();

        try {
            $manager->saveObject($state);
            self::fail('a direct save would bypass the open transaction and spend its ETag');
        } catch (\Dapr\Exceptions\IllegalStateTransition) {
        }
        $state->with_initial = 'changed';
        $state->commit();

        self::assertCount(2, $stack->history, 'one load and the commit');
        self::assertStringContainsString('"etag":"24"', (string) $stack->history[1]['request']->getBody());
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function untaggedLoadResponses(): iterable
    {
        yield 'no keys in store' => [[]];
        yield 'key returned without an ETag' => [[['key' => 'with_initial', 'data' => 'initial']]];
        yield 'key returned with an empty ETag' => [[['key' => 'with_initial', 'data' => 'initial', 'etag' => '']]];
    }

    /**
     * @param list<array<string, mixed>> $bulkResponse
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('untaggedLoadResponses')]
    public function testTwoSavesAfterAnUntaggedLoadOnALastWriteStoreBothSucceed(array $bulkResponse): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode($bulkResponse)),
            new Response(204),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->resolve(TestState::class);
        $manager->loadObject($state);

        $manager->saveObject($state);
        $manager->saveObject($state);

        self::assertCount(3, $stack->history, 'load and both untagged saves reached the sidecar');
    }
}
