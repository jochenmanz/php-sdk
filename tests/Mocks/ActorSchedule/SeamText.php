<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

/** A value of an application whose hydration waits or fails, as the test wants. */
final class SeamText
{
    public static ?Seams $seams = null;

    public function __construct(
        public string $text,
    ) {}

    /** @param array{text: string} $data */
    public static function fromArray(array $data): self
    {
        self::$seams?->point(Seams::STATE_HYDRATE, $data);

        return new self($data['text']);
    }
}
