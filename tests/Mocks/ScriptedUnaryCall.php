<?php

declare(strict_types=1);

namespace Dapr\Mocks;

/** A finished unary call that answers `wait()` with no message and the scripted status. */
class ScriptedUnaryCall extends \Grpc\UnaryCall
{
    public function __construct(
        private readonly mixed $status,
    ) {}

    #[\Override]
    public function wait()
    {
        return [null, $this->status];
    }
}
