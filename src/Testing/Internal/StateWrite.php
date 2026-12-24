<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

/**
 * Represents a single write operation in {@see FakeStateStore}, parsed from the sidecar wire format.
 *
 * @internal
 */
final readonly class StateWrite
{
    private function __construct(
        public string $key,
        public string $json,
        public string $etag,
        public bool $firstWrite,
        public bool $delete,
    ) {}

    public static function delete(string $key, string $etag): self
    {
        return new self($key, 'null', $etag, false, true);
    }

    /**
     * @return list<self>
     */
    public static function fromSave(string $body): array
    {
        /** @var list<\stdClass> $items Keep JSON objects as stdClass so `{}` does not round-trip as `[]`. */
        $items = json_decode($body, flags: JSON_THROW_ON_ERROR);

        return array_map(self::upsert(...), $items);
    }

    /**
     * @return list<self>
     */
    public static function fromTransaction(string $body): array
    {
        /** @var \stdClass $transaction */
        $transaction = json_decode($body, flags: JSON_THROW_ON_ERROR);
        /** @var list<\stdClass> $operations */
        $operations = $transaction->operations;

        return self::fromOperations($operations);
    }

    /**
     * @return list<self>
     */
    public static function fromActor(string $body): array
    {
        /** @var list<\stdClass> $operations */
        $operations = json_decode($body, flags: JSON_THROW_ON_ERROR);

        return self::fromOperations($operations);
    }

    /**
     * @param list<\stdClass> $operations
     *
     * @return list<self>
     */
    private static function fromOperations(array $operations): array
    {
        $writes = [];
        foreach ($operations as $operation) {
            /** @var \stdClass $request */
            $request = $operation->request;
            if ($operation->operation === 'upsert' && ($request->metadata->{'outbox.projection'} ?? '') === 'true') {
                continue; // the event of an outbox, which is published and not stored
            }
            $writes[] = $operation->operation === 'delete'
                ? self::delete((string) $request->key, (string) ($request->etag ?? ''))
                : self::upsert($request);
        }

        return $writes;
    }

    private static function upsert(\stdClass $item): self
    {
        $json = json_encode(
            $item->value ?? null,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return new self(
            (string) $item->key,
            $json,
            (string) ($item->etag ?? ''),
            ($item->options->concurrency ?? null) === 'first-write',
            false,
        );
    }
}
