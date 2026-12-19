<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use JsonSerializable;

final readonly class RoutingRule implements JsonSerializable
{
    public function __construct(
        public string $match,
        public string $path,
    ) {}

    /**
     * @return array{match: string, path: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['match' => $this->match, 'path' => $this->path];
    }
}
