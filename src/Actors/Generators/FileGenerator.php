<?php

declare(strict_types=1);

namespace Dapr\Actors\Generators;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Attributes\Delete;
use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;
use Dapr\Actors\Attributes\Put;
use Dapr\Actors\IActor;
use Dapr\Client\Handlers\ActorHandler;
use DI\DependencyException;
use DI\FactoryInterface;
use DI\NotFoundException;
use JetBrains\PhpStorm\Pure;
use LogicException;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\InterfaceType;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpFile;
use Nette\PhpGenerator\Type;
use ReflectionClass;
use ReflectionException;

/**
 * Class FileGenerator
 *
 * Generates an executable PHP file and evals it to create a proxy.
 *
 * @package Dapr\Actors\Generators
 */
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:kan-defect
class FileGenerator extends GenerateProxy
{
    #[Pure]
    public function __construct(
        string $interface,
        string $daprType,
        ActorHandler $actorHandler,
        private array $usings = [],
    ) {
        parent::__construct($interface, $daprType, $actorHandler);
    }

    /**
     * Returns a string that can be saved as a file
     *
     * @param string $interface The interface to generate
     * @param string|null $override_type Allows overriding the dapr type
     *
     * @return PhpFile
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public static function generate(
        string $interface,
        FactoryInterface $factory,
        string|null $overrideType = null,
    ): PhpFile {
        $reflectedInterface = new ReflectionClass($interface);
        $type = $overrideType ?? ($reflectedInterface->getAttributes(DaprType::class)[0] ?? null)?->newInstance()->type;

        // @codeCoverageIgnoreStart
        if ($type === null || $type === '') {
            throw new LogicException("{$interface} must have a DaprType attribute");
        }
        // @codeCoverageIgnoreEnd

        $generator = $factory->make(FileGenerator::class, ['interface' => $interface, 'daprType' => $type]);

        return $generator->generateFile();
    }

    public function generateFile(): PhpFile
    {
        // configure class
        $implementing = InterfaceType::from($this->interface);
        $interface = new ClassType($this->getShortClassName());
        $interface->addImplement($this->interface);
        $interface->addProperty('id')->setPublic()->setType(Type::String);
        $interface->setName($this->getShortClassName());
        $interface->addTrait(ActorTrait::class);
        $interface->addProperty('DAPR_TYPE', $this->daprType)->setType(Type::String)->setPublic();
        $interface->addProperty('reference')->setPrivate()->setType(ActorReference::class);
        $interface->setFinal(true);

        // maybe implement IActor
        $reflectedInterface = new ReflectionClass($interface);
        if (!$reflectedInterface->isSubclassOf(IActor::class)) {
            $interface->addImplement(IActor::class);
        }

        foreach ($implementing->getAttributes() as $attribute) {
            $interface->addAttribute($attribute->getName(), $attribute->getArguments());
        }

        $methods = $this->getMethods($implementing);
        foreach ($methods as $method) {
            if ($interface->hasMethod($method->getName())) {
                $interface->removeMethod($method);
            }
            $method = $this->generateMethod($method, '');
            if ($method) {
                $interface->addMember($method);
            }
        }
        $interface->addMember($this->generateConstructor());
        $interface->addMember($this->generateReference());

        // configure file
        $file = new PhpFile();
        $file->addComment('This file was automatically generated.');
        $namespace = $file->addNamespace($this->getNamespace());

        // configure namespace
        $namespace->add($interface);
        $namespace->addUse(IActor::class);
        $namespace->addUse(DaprType::class);
        $namespace->addUse(ActorTrait::class);
        $namespace->addUse(ActorReference::class);
        foreach ($this->usings as $using) {
            if (class_exists($using)) {
                $namespace->addUse($using);
            }
        }

        return $file;
    }

    protected function generateConstructor(): Method
    {
        $method = new Method('__construct');
        $method->addPromotedParameter('actorHandler')->setType(ActorHandler::class)->setPrivate();
        $method->setPublic();
        $this->usings[] = ActorHandler::class;
        $method->setBody('');

        return $method;
    }

    protected function generateReference(): Method
    {
        $method = new Method('getActorReference');
        $method->setPrivate();
        $method->setReturnType(ActorReference::class);
        $method->setBody('return $this->reference ??= new ActorReference($this->id, $this->DAPR_TYPE);');
        return $method;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getProxy(string $id): IActor
    {
        if (!class_exists($this->getFullClassName())) {
            // @mago-expect lint:no-eval — intentional: eval'ing Nette-generated namespace declarations for proxy class loading
            foreach ($this->generateFile()->getNamespaces() as $namespace) {
                eval($namespace);
            }
        }
        $reflection = new ReflectionClass($this->getFullClassName());

        /**
         * @var IActor $proxy
         */
        $proxy = $reflection->newInstance($this->actorHandler);
        $proxy->id = $id;

        return $proxy;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    protected function generateProxyMethod(Method $method, string $id): Method
    {
        $params = array_values($method->getParameters());
        $method->setPublic();
        $httpMethod = 'GET';
        if ($params !== []) {
            // @codeCoverageIgnoreStart
            if (isset($params[1])) {
                throw new LogicException(
                    "Cannot have more than one parameter on a method.\nMethod: {$method->getName()}",
                );
            }
            if ($params[0]->isReference()) {
                throw new LogicException(
                    "Cannot pass references between actors/methods.\nMethod: {$method->getName()}",
                );
            }
            // @codeCoverageIgnoreEnd
            $this->usings = array_merge($this->usings, self::getTypes($params[0]->getType()));
            $method->addBody('$data = $?;', [array_first($method->getParameters())->getName()]);
            $httpMethod = 'POST';
        }

        foreach ($method->getAttributes() as $attribute) {
            $httpMethod = match ($attribute->getName()) {
                Get::class => 'GET',
                Delete::class => 'DELETE',
                Post::class => 'POST',
                Put::class => 'PUT',
                default => $httpMethod,
            };
        }

        $method->addBody('$currentMethod = ?;', [$method->getName()]);
        $method->addBody('$httpMethod = ?;', [$httpMethod]);
        $method->addBody(
            '$result = $this->actorHandler->invokeActorMethod($httpMethod, $this->getActorReference(), $currentMethod, $data \?\? null, ?);',
            [$method->getReturnType() ?? 'array'],
        );
        $returnType = $method->getReturnType() ?? Type::Mixed;
        if ($returnType !== Type::Void) {
            $this->usings = array_merge($this->usings, self::getTypes($returnType));
            $method->addBody('return $result;');
        }

        return $method;
    }

    /**
     * Converts a type into a list of well-known types.
     *
     * @param string|null $type The type string
     *
     * @return array An array of types
     */
    #[Pure]
    private static function getTypes(string|null $type): array
    {
        if ($type === null) {
            return [Type::Void];
        }

        return explode('|', $type);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    protected function generateFailureMethod(Method $method): Method
    {
        $method->addBody('throw new \LogicException("Cannot call ? outside the actor");', [$method->getName()]);
        $method->setPublic();

        return $method;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    protected function generateGetId(Method $method, string $id): Method
    {
        $getId = new Method('getId');
        $getId->setReturnType(Type::String);
        $getId->setPublic();
        $getId->addBody('return $this->id;');

        return $getId;
    }
}
