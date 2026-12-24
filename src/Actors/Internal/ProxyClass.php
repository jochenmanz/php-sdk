<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\Internal\CacheFailure;
use ReflectionClass;

/**
 * Generates (once per interface) an {@see InternalProxy} subclass implementing the actor interface, forwarding each
 * method ({@see ProxyMethod}) to the remote actor. Written as a PHP file via {@see ProxyCache} rather than `eval()`
 * so OPcache compiles it once.
 *
 * @internal
 */
final class ProxyClass
{
    /** Bump whenever the generated source changes so cached files from older SDK versions are invalidated. */
    private const string GENERATOR_VERSION = '3';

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
     * Returns the proxy file path, generating it if absent. Unusable directories (such as a world-writable framework
     * cache) are never read from; the current user's private directory is used instead.
     *
     * @param ?string $directory preferred directory (uses the private directory when `null`)
     * @param \Closure(): string $source generated PHP source without the opening `<?php` tag
     *
     * @throws CacheFailure when neither directory is usable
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
            $own = $base->hasMethod($method->getName()) ? $base->getMethod($method->getName()) : null;
            if ($own !== null && !$own->isAbstract() && !$own->isPrivate()) {
                if (!self::inheritable($own, $method)) {
                    throw new \InvalidArgumentException(sprintf(
                        "Cannot build an actor proxy for '%s': its method %s() conflicts with an internal proxy method of the same name and a different signature. Rename the method.",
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
     * Returns whether the proxy's own method satisfies the interface declaration (public, matching parameter and
     * return types), so {@see ActorHelpers} methods such as `createReminder()` operate on the proxied actor.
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
