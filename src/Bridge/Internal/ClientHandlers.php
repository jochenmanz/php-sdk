<?php

declare(strict_types=1);

namespace Dapr\Bridge\Internal;

use Dapr\Client\DaprClient;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * The building-block handlers of the client, each of which the containers offer as a service.
 *
 * @internal
 */
final class ClientHandlers
{
    private function __construct() {}

    /**
     * @return list<class-string> the types of the client's computed properties, so that a new one is a service at once
     */
    public static function classes(): array
    {
        $classes = [];
        foreach (new ReflectionClass(DaprClient::class)->getProperties(ReflectionProperty::IS_VIRTUAL) as $property) {
            $type = $property->getType();
            if ($type instanceof ReflectionNamedType) {
                /** @var class-string $class */
                $class = $type->getName();
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
