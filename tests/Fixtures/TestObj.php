<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

#[\AllowDynamicProperties]
final class TestObj
{
    public string $foo;

    public static function fromArray(array $data): self
    {
        $obj = new self();
        $obj->foo = $data['foo'] ?? '';
        return $obj;
    }
}
