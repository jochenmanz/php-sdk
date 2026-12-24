<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Client\Internal\OutgoingCalls;

/**
 * The calls that the open turns waited for when a nested turn began. One of them has led to it.
 *
 * @internal
 */
final readonly class EnclosingCalls
{
    /** @param array<int, list<int>> $byTurn */
    private function __construct(
        private array $byTurn,
    ) {}

    public static function of(Active $active): self
    {
        return new self(array_map(
            static fn(?OutgoingCalls $calls): array => $calls?->open() ?? [],
            $active->openTurns,
        ));
    }

    /**
     * The nested turn has failed, and undone the changes of the turns that are still open. One that began later cannot have
     * led to it, so none of its calls will tell it.
     */
    public function mustReportFailure(?Active $left): void
    {
        foreach ($left->openTurns ?? [] as $turnId => $calls) {
            $calls?->mustReportFailure($this->byTurn[$turnId] ?? []);
        }
    }
}
