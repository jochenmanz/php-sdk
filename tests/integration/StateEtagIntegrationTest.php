<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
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
        $saved = $this->state->trySave(self::STORE, $this->key, ['version' => 3], $etag, $mode);

        self::assertSame(!$mode->isFirstWrite(), $saved);
        self::assertSame(['version' => $saved ? 3 : 2], $this->state->get(self::STORE, $this->key));
    }

    #[DataProvider('concurrencyModes')]
    public function testSaveWithEmptyEtagOnMissingAndExistingKey(Consistency $mode): void
    {
        self::assertNull($this->state->get(self::STORE, $this->key));
        self::assertTrue($this->state->trySave(self::STORE, $this->key, ['version' => 1], '', $mode));
        self::assertSame(['version' => 1], $this->state->get(self::STORE, $this->key));

        // Redis accepts the empty tag on create, but first-write rejects it on an existing key.
        $error = null;
        try {
            self::assertTrue($this->state->trySave(self::STORE, $this->key, ['version' => 2], '', $mode));
        } catch (DaprException $exception) {
            $error = $exception;
        }

        self::assertSame($mode->isFirstWrite() ? 500 : null, $error?->getStatusCode());
        self::assertSame($mode->isFirstWrite() ? 'ERR_STATE_SAVE' : null, $error?->getDaprErrorCode());
        self::assertSame(['version' => $mode->isFirstWrite() ? 1 : 2], $this->state->get(self::STORE, $this->key));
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
        self::assertSame($mode->isFirstWrite() ? 500 : null, $error?->getStatusCode());
        self::assertSame($mode->isFirstWrite() ? 'ERR_STATE_TRANSACTION' : null, $error?->getDaprErrorCode());
        self::assertSame(['version' => $mode->isFirstWrite() ? 2 : 3], $this->state->get(self::STORE, $this->key));
    }

    public function testFirstWriteTransactionUpsertWithCurrentEtag(): void
    {
        $this->state->save(self::STORE, $this->key, ['version' => 1]);
        $etag = $this->state->getWithEtag(self::STORE, $this->key)->etag;
        self::assertNotNull($etag);

        $this->state->transaction(self::STORE, [
            new UpsertTransactionRequest(
                $this->key,
                ['version' => 2],
                $etag,
                consistency: Consistency::StrongFirstWrite,
            ),
        ]);

        self::assertSame(['version' => 2], $this->state->get(self::STORE, $this->key));
    }

    #[DataProvider('concurrencyModes')]
    public function testConditionalDeleteWithStaleEtag(Consistency $mode): void
    {
        $etag = $this->replaceValueAndReturnStaleEtag();
        self::assertFalse($this->state->tryDelete(self::STORE, $this->key, $etag, $mode));
        $current = $this->state->getWithEtag(self::STORE, $this->key);
        self::assertSame(['version' => 2], $current->value);
        self::assertNotNull($current->etag);

        self::assertTrue($this->state->tryDelete(self::STORE, $this->key, $current->etag, $mode));
        self::assertNull($this->state->get(self::STORE, $this->key));
    }

    private function replaceValueAndReturnStaleEtag(): string
    {
        $this->state->save(self::STORE, $this->key, ['version' => 1]);
        $etag = $this->state->getWithEtag(self::STORE, $this->key)->etag;
        self::assertNotNull($etag);

        $this->state->save(self::STORE, $this->key, ['version' => 2]);
        $current = $this->state->getWithEtag(self::STORE, $this->key);
        self::assertNotNull($current->etag);
        self::assertNotSame($etag, $current->etag);
        self::assertSame(['version' => 2], $current->value);

        return $etag;
    }
}
