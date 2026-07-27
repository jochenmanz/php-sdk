<?php

declare(strict_types=1);

namespace Dapr\Serialization;

use Dapr\exceptions\DaprException;
use Dapr\Serialization\Attributes\AlwaysObject;
use Dapr\Serialization\Serializers\ISerialize;
use Exception;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;
use stdClass;

/**
 * Class Serializer
 * @package Dapr\Serialization
 */
// @mago-expect lint:cyclomatic-complexity — core serialization logic
class Serializer implements ISerializer
{
    public function __construct(
        private SerializationConfig $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * @inheritDoc
     *
     * @return string
     */
    #[\Override]
    public function asJson(mixed $value, int $flags = 0): string
    {
        return json_encode($this->asArray($value), $flags);
    }

    /**
     * @inheritDoc
     */
    // @mago-expect lint:halstead — complex serialization dispatch
    #[\Override]
    public function asArray(mixed $value): mixed
    {
        switch (true) {
            case is_array($value):
                return array_map($this->asArray(...), $value);
            case is_object($value):
                if ($value instanceof Exception) {
                    return DaprException::serializeToArray($value);
                }

                $typeName = $value::class;
                $serializer = $this->getSerializer($typeName);
                if ($serializer) {
                    return $serializer->serialize($value, $this);
                }
                if ($value instanceof ISerialize) {
                    return $value->serialize($value, $this);
                }

                $obj = [];
                $reflectionClass = null;
                if (class_exists($typeName)) {
                    try {
                        $reflectionClass = new ReflectionClass($typeName);
                    } catch (ReflectionException) {
                        $this->logger->debug('Could not create reflection for {type}', ['type' => $typeName]);
                    }
                }
                foreach ($value as $propName => $propValue) {
                    $isAlwaysObjectCandidate = is_array($propValue)
                        && $propValue === []
                        && isset($reflectionClass)
                        && $reflectionClass->hasProperty($propName);

                    if (!$isAlwaysObjectCandidate) {
                        $obj[$propName] = $this->asArray($propValue);
                        continue;
                    }

                    $attrs = $reflectionClass->getProperty($propName)->getAttributes(AlwaysObject::class);
                    $obj[$propName] = isset($attrs[0]) ? new stdClass() : [];
                }
                if ($obj === [] && isset($reflectionClass)) {
                    $attrs = $reflectionClass->getAttributes(AlwaysObject::class);
                    if (isset($attrs[0])) {
                        $obj = new stdClass();
                    }
                }

                return $obj;
            default:
                $serializer = $this->getSerializer(gettype($value));
                if ($serializer) {
                    return $serializer->serialize($value, $this);
                }

                return $value;
        }
    }

    private function getSerializer(string $type): ISerialize|null
    {
        return $this->config->serializers[$type] ?? null;
    }
}
