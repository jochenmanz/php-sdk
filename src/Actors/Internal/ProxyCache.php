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
     * The directory proxies go to when nobody configured one: a private folder per operating-system user.
     */
    public static function defaultDirectory(): string
    {
        return ProxyCachePath::defaultDirectory();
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
        $directory = dirname($path);
        if (!is_dir($directory)) {
            $permissions = self::creationMode($directory);
            self::quietly(static fn(): bool => mkdir($directory, $permissions, true));
        }
        ProxyCachePath::assertDirectory($directory);
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            $this->store($path, "<?php\n\ndeclare(strict_types=1);\n\n" . $source());
        }
        ProxyCachePath::assertFile($path);

        return $path;
    }

    private static function creationMode(string $directory): int
    {
        while (basename($directory) === '.' && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }
        $parent = realpath(dirname($directory));
        $path = rtrim((string) $parent, '/\\') . DIRECTORY_SEPARATOR . basename($directory);

        return $path === self::defaultDirectory() ? 0o700 : 0o755;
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
        // Write to a temporary file and rename it, so a concurrent request never requires a half-written class
        $temporary = self::quietly(static fn(): string|false => tempnam($directory, 'proxy'));
        if ($temporary === false) {
            throw self::unwritable($directory);
        }
        try {
            if (
                dirname($temporary) !== realpath($directory)
                || self::quietly(static fn(): int|false => file_put_contents($temporary, $contents)) !== strlen(
                    $contents,
                )
                || !self::quietly(static fn(): bool => chmod($temporary, 0o644))
                || !self::quietly(static fn(): bool => rename($temporary, $path))
            ) {
                throw self::unwritable($directory);
            }
        } finally {
            self::quietly(static fn(): bool => unlink($temporary));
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

    private static function unwritable(string $directory): \Dapr\Exceptions\CacheFailure
    {
        return new \Dapr\Exceptions\CacheFailure(
            "Cannot write actor proxy classes to '{$directory}'. Use a trusted, writable directory, pass another directory to "
            . 'ActorProxy, or generate the proxies ahead of time with ProxyClass::warm().',
        );
    }
}
