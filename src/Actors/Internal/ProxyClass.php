<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\CacheFailure;
use ReflectionClass;

/**
 * Generates, once per interface, a subclass of {@see InternalProxy} that implements the actor interface, so a proxy
 * can be passed wherever the interface is type-hinted. Each interface method ({@see ProxyMethod}) forwards to the
 * remote actor. The class is a PHP file in a cache directory ({@see ProxyCache}), never `eval()`'d code, so opcache
 * compiles it once.
 *
 * @internal
 */
final class ProxyClass
{
    /** Bump when the generated source changes, so cached files of an older SDK are not reused. */
    private const string GENERATOR_VERSION = '2';

    /**
     * @param class-string $interface
     * @param ?string $cacheDir where the generated files live; {@see ProxyCache::defaultDirectory()} when null
     *
     * @return class-string<InternalProxy>
     *
     * @throws \InvalidArgumentException when `$interface` is not an interface, or declares a method named like one the
     *     proxy uses internally
     * @throws \RuntimeException when the proxy file is missing and the directory is not writable
     */
    public static function for(string $interface, ?string $cacheDir = null): string
    {
        [$reflection, $short] = self::describe($interface);
        $class = __NAMESPACE__ . '\\Generated\\' . $short;
        if (!class_exists($class, false)) {
            require_once self::file($cacheDir, $short, static fn(): string => self::source($reflection, $short));
        }

        /** @var class-string<InternalProxy> $class */
        return $class;
    }

    /**
     * @param list<class-string> $interfaces
     *
     * @return list<string> the proxy files, one per interface
     *
     * @throws \InvalidArgumentException when an entry is not an interface
     * @throws \RuntimeException when `$cacheDir` is not writable
     */
    public static function warm(array $interfaces, string $cacheDir): array
    {
        $cache = new ProxyCache($cacheDir);
        $files = [];
        foreach ($interfaces as $interface) {
            [$reflection, $short] = self::describe($interface);
            $files[] = $cache->write($short, static fn(): string => self::source($reflection, $short));
        }

        return $files;
    }

    /**
     * The file of a proxy class, written when it is missing. A directory that cannot be used, such as a framework cache
     * that others may write to, is never read from: the private directory of the current user takes its place.
     *
     * @param ?string $directory the preferred directory; the private one when null
     * @param \Closure(): string $source the class's source, without the opening `<?php`
     *
     * @throws CacheFailure when neither directory can be used
     */
    private static function file(?string $directory, string $shortClass, \Closure $source): string
    {
        $private = new ProxyCache(ProxyCache::defaultDirectory());
        if ($directory === null) {
            return $private->write($shortClass, $source);
        }

        try {
            return new ProxyCache($directory)->write($shortClass, $source);
        } catch (CacheFailure $failure) {
            try {
                return $private->write($shortClass, $source);
            } catch (CacheFailure) {
                throw $failure;
            }
        }
    }

    /**
     * @param class-string $interface
     *
     * @return array{ReflectionClass<object>, string} the interface and its proxy's short class name
     */
    private static function describe(string $interface): array
    {
        if (!interface_exists($interface)) {
            throw new \InvalidArgumentException(
                "Cannot build an actor proxy for '{$interface}': it is not an interface. Pass the interface the actor implements.",
            );
        }

        $reflection = new ReflectionClass($interface);
        $version = ProxyCache::version($reflection, self::GENERATOR_VERSION);

        return [$reflection, 'Proxy_' . str_replace('\\', '_', $reflection->getName()) . '_' . $version];
    }

    private static function source(ReflectionClass $interface, string $short): string
    {
        $base = new ReflectionClass(InternalProxy::class);
        $methods = [];
        foreach ($interface->getMethods() as $method) {
            if ($base->hasMethod($method->getName()) && !$base->getMethod($method->getName())->isAbstract()) {
                if (!self::inheritable($base->getMethod($method->getName()), $method)) {
                    throw new \InvalidArgumentException(sprintf(
                        "Cannot build an actor proxy for '%s': its method %s() has the name of a method the proxy has itself, with another signature. Rename the method.",
                        $interface->getName(),
                        $method->getName(),
                    ));
                }

                continue;
            }
            $methods[] = ProxyMethod::source($method);
        }

        return sprintf(
            "namespace %s\\Generated;\n\nfinal class %s extends \\%s implements \\%s\n{\n%s\n}\n",
            __NAMESPACE__,
            $short,
            InternalProxy::class,
            $interface->getName(),
            implode("\n", $methods),
        );
    }

    /**
     * Whether the proxy's own method can stand for the interface's: it is public and has the same parameters and return
     * type, so PHP accepts the class and a call does what the interface promises (an `ActorTrait` helper such as
     * `createReminder()` acts on the proxied actor).
     */
    private static function inheritable(\ReflectionMethod $own, \ReflectionMethod $declared): bool
    {
        $signature = static fn(\ReflectionMethod $method): array => [
            array_map(static fn(\ReflectionParameter $parameter): array => [
                (string) $parameter->getType(),
                $parameter->isOptional(),
                $parameter->isVariadic(),
                $parameter->isPassedByReference(),
            ], $method->getParameters()),
            (string) $method->getReturnType(),
        ];

        return $own->isPublic() && $signature($own) === $signature($declared);
    }
}
