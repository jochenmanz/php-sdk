<?php

declare(strict_types=1);


namespace Dapr\Deserialization;

use Dapr\Deserialization\Attributes\ArrayOf;
use Dapr\Deserialization\Attributes\AsClass;
use Dapr\Deserialization\Deserializers\IDeserialize;
use Dapr\exceptions\DaprException;
use Exception;
use JetBrains\PhpStorm\Pure;
use Nette\PhpGenerator\Method;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

/**
 * Class Deserializer
 *
 * The default deserializer
 *
 * @package Dapr\Deserialization
 */
class Deserializer implements IDeserializer
{
    public function __construct(
        protected DeserializationConfig $config,
        protected LoggerInterface $logger,
    ) {}

    /**
     * @inheritDoc
     */
    #[\Override]
    #[Pure]
    public function isException(mixed $item): bool
    {
        return is_array($item) && isset($item['errorCode'], $item['message']);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getException(array $array): Exception
    {
        return DaprException::deserializeFromArray($array);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function detectFromParameter(ReflectionParameter $parameter, mixed $data): mixed
    {
        $arrayOf = $this->isArrayOf($parameter);
        if ($arrayOf) {
            return $this->fromArrayOf($arrayOf, $data);
        }

        $className = $this->isClass($parameter);
        if ($className) {
            return $this->fromValue($className, $data);
        }

        $type = $this->getTypeFromType($parameter->getType());

        return $this->fromValue($type, $data);
    }

    private function isArrayOf(ReflectionParameter|ReflectionMethod|ReflectionProperty|Method $reflection): string|false
    {
        $attr = $reflection->getAttributes(ArrayOf::class);
        if ($reflection instanceof Method) {
            return isset($attr[0]) ? $attr[0]->getArguments()[0] : false;
        }

        return isset($attr[0]) ? $attr[0]->newInstance()->type : false;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function fromArrayOf(string $as, array $array): array
    {
        return array_map(fn($item) => $this->fromValue($as, $item), $array);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function fromValue(string $as, mixed $value): mixed
    {
        if (str_ends_with($as, '[]')) {
            $arrayType = substr($as, 0, strpos($as, '[]'));
            return $this->fromArrayOf($arrayType, $value);
        }

        $deserializer = $this->getDeserializer($as);
        if ($deserializer) {
            return $deserializer->deserialize($value, $this);
        }

        if (!class_exists($as)) {
            return $value;
        }

        if ($value === null) {
            return null;
        }

        try {
            $reflection = new ReflectionClass($as);
            if ($reflection->implementsInterface(IDeserialize::class)) {
                $callback = [$as, 'deserialize'];

                return $callback($value, $this);
            }
            $obj = $reflection->newInstanceWithoutConstructor();

            // @codeCoverageIgnoreStart
        } catch (ReflectionException $exception) {
            $this->logger->warning('Failure trying to deserialize to {as}: {exception}', [
                'as' => $as,
                'exception' => $exception,
            ]);

            return $value;
        }
        // @codeCoverageIgnoreEnd

        foreach ($value as $propName => $propValue) {
            if ($reflection->hasProperty($propName)) {
                $obj->$propName = $this->detectFromProperty($reflection->getProperty($propName), $propValue);
                continue;
            }
            $obj->$propName = $propValue;
        }

        return $obj;
    }

    private function getDeserializer(string $type): IDeserialize|null
    {
        return (new class($this->config, $type) extends DeserializationConfig {
            public IDeserialize|null $deserializer;

            #[Pure]
            public function __construct(DeserializationConfig $config, $type)
            {
                $this->deserializer = $config->deserializers[$type] ?? null;
            }
        })->deserializer;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function detectFromProperty(ReflectionProperty $property, mixed $data): mixed
    {
        $arrayOf = $this->isArrayOf($property);
        if ($arrayOf) {
            return $this->fromArrayOf($arrayOf, $data);
        }

        $className = $this->isClass($property);
        if ($className) {
            return $this->fromValue($className, $data);
        }

        $type = $this->getTypeFromType($property->getType());

        return $this->fromValue($type, $data);
    }

    private function isClass(ReflectionProperty|ReflectionMethod|ReflectionParameter|Method $reflection): string|false
    {
        $attr = $reflection->getAttributes(AsClass::class);

        if ($reflection instanceof Method) {
            return isset($attr[0]) ? $attr[0]->getArguments()[0] : false;
        }

        return isset($attr[0]) ? $attr[0]->newInstance()->type : false;
    }

    private function getTypeFromType(ReflectionType|null|string $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }

        return 'mixed';
    }

    #[\Override]
    public function detectTypeNameFromProperty(ReflectionProperty $property): string
    {
        $arrayOf = $this->isArrayOf($property);
        if ($arrayOf) {
            return $arrayOf . '[]';
        }

        $className = $this->isClass($property);
        if ($className) {
            return $className;
        }

        return $this->getTypeFromType($property->getType());
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function detectFromMethod(ReflectionMethod $method, mixed $data): mixed
    {
        $arrayOf = $this->isArrayOf($method);
        if ($arrayOf) {
            return $this->fromArrayOf($arrayOf, $data);
        }

        $className = $this->isClass($method);
        if ($className) {
            return $this->fromValue($className, $data);
        }

        $type = $this->getTypeFromType($method->getReturnType());

        return $this->fromValue($type, $data);
    }

    /**
     * @inheritDoc
     * @codeCoverageIgnore
     */
    #[\Override]
    public function fromJson(string $as, string $json): mixed
    {
        return $this->fromValue($as, json_decode($json, true));
    }

    /**
     * @param Method $method
     * @param mixed $data
     *
     * @return mixed
     * @codeCoverageIgnore Same implementation
     */
    #[\Override]
    public function detectFromGeneratorMethod(Method $method, mixed $data): mixed
    {
        $arrayOf = $this->isArrayOf($method);
        if ($arrayOf) {
            return $this->fromArrayOf($arrayOf, $data);
        }

        $className = $this->isClass($method);
        if ($className) {
            return $this->fromValue($className, $data);
        }

        $type = $this->getTypeFromType($method->getReturnType());

        return $this->fromValue($type, $data);
    }
}
