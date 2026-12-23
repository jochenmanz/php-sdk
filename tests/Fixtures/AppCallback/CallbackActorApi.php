<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

#[\Dapr\Actors\Attributes\ActorInterface]
interface CallbackActorApi extends CallbackEcho
{
    public function reflect(bool|string $value): array;

    public function whoAmI(): string;

    public function bump(): int;

    public function bumpAndFail(): never;

    public function fail(): never;

    public function relay(): mixed;

    public function tick(mixed $data = null): void;
}
