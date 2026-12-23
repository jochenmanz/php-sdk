<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryFilter implements \JsonSerializable
{
    public function __construct(
        public ?array $EQ = null,
        public ?array $IN = null,
        public ?array $AND = null,
        public ?array $OR = null,
    ) {}

    public function jsonSerialize(): array
    {
        $data = [];
        if ($this->EQ !== null) {
            $data['EQ'] = $this->EQ;
        }
        if ($this->IN !== null) {
            $data['IN'] = $this->IN;
        }
        if ($this->AND !== null) {
            $data['AND'] = $this->AND;
        }
        if ($this->OR !== null) {
            $data['OR'] = $this->OR;
        }
        return $data;
    }
}
