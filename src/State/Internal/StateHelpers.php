<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\State\Attributes\StateStore;
use LogicException;
use ReflectionClass;

/**
 * Trait StateHelpers
 * @package Dapr\State\Internal
 */
trait StateHelpers
{
    /**
     * Get the StateStore attribute for the current class.
     *
     * @param ReflectionClass $reflection
     *
     * @return StateStore
     */
    private static function getDescription(ReflectionClass $reflection): StateStore
    {
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            $attributes = $class->getAttributes(StateStore::class);
            if (count($attributes) > 0) {
                return $attributes[0]->newInstance();
            }
        }
        throw new LogicException('Tried to load state without a Dapr\State\Attributes\StateStore attribute');
    }
}
