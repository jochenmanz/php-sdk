<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\State\StateItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StateEtagIntegrationTest extends TestCase
{
    private const string STORE = 'statestore';

    private StateHandler $state;
    private string $key;

    #[\Override]
    protected function setUp(): void
    {
        $this->state = DaprClient::create()->state;
        $this->key = 'etag-' . bin2hex(random_bytes(8));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->state->delete(self::STORE, $this->key);
    }

    public static function concurrencyModes(): iterable
    {
        yield 'first-write' => [Consistency::StrongFirstWrite];
        yield 'last-write' => [Consistency::StrongLastWrite];
    }

    #[DataProvider('concurrencyModes')]
    public function testSaveWithStaleEtag(Consistency $mode): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        try {
            $this->state->save(self::STORE, new StateItem($this->key, ['version' => 3], $mode, $etag));
            self::fail('A stale ETag was saved.');
        } catch (EtagConflict) {
        }
        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key)->value);
    }

    public function testBulkSaveWithDefaultOptionsRejectsStaleEtag(): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        $error = null;
        try {
            $this->state->save(self::STORE, new StateItem($this->key, ['version' => 3], etag: $etag));
        } catch (DaprException $exception) {
            $error = $exception;
        }

        self::assertSame(409, $error?->getStatusCode());
        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key)->value);
    }

    public function testSaveWithEmptyEtagAndDefaultOptionsOverwritesExistingKey(): void
    {
        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 1]));

        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 2], etag: ''));
        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key)->value);
    }

    #[DataProvider('concurrencyModes')]
    public function testSaveWithEmptyEtagOnMissingAndExistingKey(Consistency $mode): void
    {
        self::assertNull($this->state->get(self::STORE, $this->key)->value);
        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 1], $mode, ''));
        self::assertSame(['version' => 1], $this->state->get(self::STORE, $this->key)->value);

        // Redis accepts the empty tag on create, but first-write rejects it on an existing key.
        $error = null;
        try {
            $this->state->save(self::STORE, new StateItem($this->key, ['version' => 2], $mode, ''));
        } catch (DaprException $exception) {
            $error = $exception;
        }

        self::assertSame($mode->isFirstWrite() ? 500 : null, $error?->getStatusCode());
        self::assertSame($mode->isFirstWrite() ? 'ERR_STATE_SAVE' : null, $error?->getDaprErrorCode());
        self::assertSame(['version' => $mode->isFirstWrite() ? 1 : 2], $this->state->get(self::STORE, $this->key)->value);
    }

    #[DataProvider('concurrencyModes')]
    public function testTransactionUpsertWithStaleEtag(Consistency $mode): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        $error = null;
        try {
            $this->state->transaction(self::STORE, [
                new UpsertTransactionRequest($this->key, ['version' => 3], $etag, consistency: $mode),
            ]);
        } catch (DaprException $exception) {
            $error = $exception;
        }

        // The transaction endpoint reports this Redis rejection as 500.
        self::assertSame(500, $error?->getStatusCode());
        self::assertSame('ERR_STATE_TRANSACTION', $error?->getDaprErrorCode());
        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key)->value);
    }

    public function testFirstWriteTransactionUpsertWithCurrentEtag(): void
    {
        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 1]));
        $etag = $this->state->get(self::STORE, $this->key)->etag;
        self::assertNotNull($etag);

        $this->state->transaction(self::STORE, [
            new UpsertTransactionRequest(
                $this->key,
                ['version' => 2],
                $etag,
                consistency: Consistency::StrongFirstWrite,
            ),
        ]);

        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key)->value);
    }

    #[DataProvider('concurrencyModes')]
    public function testConditionalDeleteWithStaleEtag(Consistency $mode): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        try {
            $this->state->delete(self::STORE, new DeleteTransactionRequest($this->key, $etag, consistency: $mode));
            self::fail('A stale ETag deleted the key.');
        } catch (EtagConflict) {
        }
        $current = $this->state->get(self::STORE, $this->key);
        self::assertSame(['version' => 2], $current->value);
        self::assertNotNull($current->etag);

        $this->state->delete(self::STORE, new DeleteTransactionRequest($this->key, $current->etag, consistency: $mode));
        self::assertNull($this->state->get(self::STORE, $this->key)->value);
    }

    public function testTransactionDeleteChecksEtagWithLastWrite(): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        $error = null;
        try {
            $this->state->transaction(self::STORE, [
                new DeleteTransactionRequest($this->key, $etag, consistency: Consistency::StrongLastWrite),
            ]);
        } catch (DaprException $exception) {
            $error = $exception;
        }

        self::assertSame('ERR_STATE_TRANSACTION', $error?->getDaprErrorCode());
        $current = $this->state->get(self::STORE, $this->key);
        self::assertSame(['version' => 2], $current->value);
        self::assertNotNull($current->etag);
        $this->state->transaction(self::STORE, [
            new DeleteTransactionRequest($this->key, $current->etag, consistency: Consistency::StrongLastWrite),
        ]);
        self::assertNull($this->state->get(self::STORE, $this->key)->value);
    }

    private function replaceValueAndReturnStaleEtag(): string
    {
        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 1]));
        $etag = $this->state->get(self::STORE, $this->key)->etag;
        self::assertNotNull($etag);

        $this->state->save(self::STORE, new StateItem($this->key, ['version' => 2]));
        $current = $this->state->get(self::STORE, $this->key);
        self::assertNotNull($current->etag);
        self::assertNotSame($etag, $current->etag);
        self::assertSame(['version' => 2], $current->value);

        return $etag;
    }
}
