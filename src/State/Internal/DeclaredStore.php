<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\State\Attributes\StateStore;
use LogicException;
use ReflectionClass;

/**
 * The state store that a class or one of its parents declares with an attribute.
 *
 * @internal
 */
final class DeclaredStore
{
    private function __construct() {}

    /**
     * @throws LogicException when no class declares one
     */
    public static function of(ReflectionClass $reflection): StateStore
    {
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            $attributes = $class->getAttributes(StateStore::class);
            if ($attributes !== []) {
                return $attributes[0]->newInstance();
            }
        }
        throw new LogicException('Tried to load state without a Dapr\State\Attributes\StateStore attribute');
    }
}
