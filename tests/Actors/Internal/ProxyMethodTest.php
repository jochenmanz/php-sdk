<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Internal\ProxyMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

interface ProxyMethodShapes
{
    public static function make(): self;

    public function &byReference(): array;

    public function byReferenceParameter(array &$values): void;

    public function variadic(string ...$names): int;

    public function optional(?string $name = 'x'): ?string;

    public function untyped($value);

    public function nothing(): void;

    public function fails(): never;

    public function getType(): string;

    public function getId(): string;

    public function remind(string $name, $data): void;

    public function onActivation(): void;
}

/**
 * The generated source of each proxy method. A change to this output must bump `ProxyClass::GENERATOR_VERSION`, so the
 * proxies cached on disk are regenerated.
 */
final class ProxyMethodTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function shapes(): iterable
    {
        yield 'static' => ['make', <<<'PHP'
                    public static function make(): \Dapr\Tests\Actors\Internal\ProxyMethodShapes
                    {
                        throw new \BadMethodCallException('Static method ' . 'make' . ' cannot be called on a remote actor');
                    }

                PHP];
        yield 'by-reference return' => ['byReference', <<<'PHP'
                    public function &byReference(): array
                    {
                        return $this->invokeRemote('byReference', \func_get_args());
                    }

                PHP];
        yield 'by-reference parameter' => ['byReferenceParameter', <<<'PHP'
                    public function byReferenceParameter(&$values): void
                    {
                        $this->invokeRemote('byReferenceParameter', \func_get_args());
                    }

                PHP];
        yield 'variadic' => ['variadic', <<<'PHP'
                    public function variadic(...$names): int
                    {
                        return $this->invokeRemote('variadic', \func_get_args());
                    }

                PHP];
        yield 'optional' => ['optional', <<<'PHP'
                    public function optional($name = null): ?string
                    {
                        return $this->invokeRemote('optional', \func_get_args());
                    }

                PHP];
        yield 'untyped' => ['untyped', <<<'PHP'
                    public function untyped($value)
                    {
                        return $this->invokeRemote('untyped', \func_get_args());
                    }

                PHP];
        yield 'void' => ['nothing', <<<'PHP'
                    public function nothing(): void
                    {
                        $this->invokeRemote('nothing', \func_get_args());
                    }

                PHP];
        yield 'never' => ['fails', <<<'PHP'
                    public function fails(): never
                    {
                        $this->invokeRemote('fails', \func_get_args()); throw new \LogicException('fails' . '() returned');
                    }

                PHP];
        yield 'getType' => ['getType', <<<'PHP'
                    public function getType(): string
                    {
                        return $this->getActorReference()->getActorType();
                    }

                PHP];
        yield 'getId' => ['getId', <<<'PHP'
                    public function getId(): string
                    {
                        return $this->getActorReference()->getActorId();
                    }

                PHP];
        yield 'remind' => ['remind', <<<'PHP'
                    public function remind($name, $data): void
                    {
                        throw new \BadMethodCallException('remind' . '() is called by the actor runtime, not through a proxy');
                    }

                PHP];
        yield 'onActivation' => ['onActivation', <<<'PHP'
                    public function onActivation(): void
                    {
                        throw new \BadMethodCallException('onActivation' . '() is called by the actor runtime, not through a proxy');
                    }

                PHP];
    }

    #[DataProvider('shapes')]
    public function testGeneratesTheSourceOfEachSignatureShape(string $method, string $expected): void
    {
        self::assertSame($expected, ProxyMethod::source(new ReflectionMethod(ProxyMethodShapes::class, $method)));
    }
}
