<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * The directory that holds the generated actor proxy classes, one PHP file per class. Files are written once,
 * atomically, and loaded with `require`, so opcache compiles each proxy once instead of on every request.
 *
 * @internal
 */
final readonly class ProxyCache
{
    public function __construct(
        private string $directory,
    ) {}

    /**
     * The directory proxies go to when nobody configured one: a `dapr-actor-proxies` folder in the system temp
     * directory. Frameworks pass their own cache directory instead.
     */
    public static function defaultDirectory(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'dapr-actor-proxies';
    }

    public function path(string $shortClass): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $shortClass . '.php';
    }

    /**
     * Loads the class from its file, writing the file first when it does not exist yet.
     *
     * @param \Closure(): string $source the class's source, without the opening `<?php`
     *
     * @throws \RuntimeException when the file is missing and cannot be written
     */
    public function load(string $shortClass, \Closure $source): void
    {
        require_once $this->write($shortClass, $source);
    }

    /**
     * Writes the class's file unless it exists, without loading it.
     *
     * @param \Closure(): string $source the class's source, without the opening `<?php`
     *
     * @return string the file
     *
     * @throws \RuntimeException when the file is missing and cannot be written
     */
    public function write(string $shortClass, \Closure $source): string
    {
        $path = $this->path($shortClass);
        if (!is_file($path)) {
            $this->store($path, "<?php\n\ndeclare(strict_types=1);\n\n" . $source());
        }

        return $path;
    }

    /**
     * A key that changes when the contents of the interface's file, of a file of an interface it extends, or the
     * generator change, so a cached proxy file is never stale. Contents, not modification times: a deployment can
     * replace a file without changing its timestamp.
     *
     * @param \ReflectionClass<object> $interface
     */
    public static function version(\ReflectionClass $interface, string $generatorVersion): string
    {
        $parts = [$generatorVersion, $interface->getName()];
        foreach ([$interface, ...array_values($interface->getInterfaces())] as $declared) {
            $file = $declared->getFileName();
            $contents = $file !== false && is_file($file) ? hash_file('xxh128', $file) : false;
            $parts[] = $declared->getName() . '@' . ($contents === false ? '' : $contents);
        }

        return substr(hash('xxh128', implode('|', $parts)), 0, 16);
    }

    private function store(string $path, string $contents): void
    {
        $directory = dirname($path);
        if (
            !is_dir($directory)
            && !self::quietly(static fn(): bool => mkdir($directory, 0o775, true))
            && !is_dir($directory)
        ) {
            throw self::unwritable($directory);
        }

        // Write to a temporary file and rename it, so a concurrent request never requires a half-written class
        $temporary = self::quietly(static fn(): string|false => tempnam($directory, 'proxy'));
        if (
            $temporary === false
            || self::quietly(static fn(): int|false => file_put_contents($temporary, $contents)) === false
        ) {
            throw self::unwritable($directory);
        }
        self::quietly(static fn(): bool => chmod($temporary, 0o664));
        if (!self::quietly(static fn(): bool => rename($temporary, $path))) {
            self::quietly(static fn(): bool => unlink($temporary));
            if (!is_file($path)) {
                throw self::unwritable($directory);
            }
        }
    }

    /**
     * Runs a filesystem call with its warnings silenced: the result says whether it worked.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private static function quietly(\Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private static function unwritable(string $directory): \RuntimeException
    {
        return new \RuntimeException(
            "Cannot write actor proxy classes to '{$directory}'. Make it writable, pass another directory to "
            . 'ActorProxy, or generate the proxies ahead of time with ProxyClass::warm().',
        );
    }
}
