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
class Serializer implements ISerializer
{
    public function __construct(
        protected SerializationConfig $config,
        protected LoggerInterface $logger,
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
    #[\Override]
    public function asArray(mixed $value): mixed
    {
        switch (true) {
            case is_array($value):
                return array_map([$this, 'asArray'], $value);
            case is_object($value):
                if ($value instanceof Exception) {
                    return DaprException::serializeToArray($value);
                }

                $typeName = get_class($value);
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
                    if (
                        is_array($propValue)
                        && $propValue === []
                        && isset($reflectionClass)
                        && $reflectionClass->hasProperty($propName)
                    ) {
                        $attrs = $reflectionClass->getProperty($propName)->getAttributes(AlwaysObject::class);
                        if (isset($attrs[0])) {
                            $obj[$propName] = new stdClass();
                        } else {
                            $obj[$propName] = [];
                        }
                    } else {
                        $obj[$propName] = $this->asArray($propValue);
                    }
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
        return (new class($this->config, $type) extends SerializationConfig {
            public ISerialize|null $serializer;

            public function __construct(SerializationConfig $config, string $type)
            {
                $this->serializer = $config->serializers[$type] ?? null;
            }
        })->serializer;
    }
}
