<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

/**
 * One write to a {@see FakeStateStore}, read from the sidecar's wire format.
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
        /** @var list<\stdClass> $items Objects stay objects, so `{}` is not read back as `[]` */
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
        $writes = [];
        foreach ($operations as $operation) {
            /** @var \stdClass $request */
            $request = $operation->request;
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
