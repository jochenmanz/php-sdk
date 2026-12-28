<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/** Files and parent directories that may safely hold executable proxy code. @internal */
final class ProxyCachePath
{
    public static function defaultDirectory(): string
    {
        return self::temporaryDirectory('dapr-actor-proxies');
    }

    /** One for each user, because users cannot trust the files of each other. */
    public static function temporaryDirectory(string $name): string
    {
        $temporary = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();

        return rtrim($temporary, '/\\') . DIRECTORY_SEPARATOR . "{$name}-" . self::effectiveUser();
    }

    public static function assertDirectory(string $directory): void
    {
        $absolute = self::absolutePath($directory);
        $mode = self::trustedMode($absolute);
        $permissions = realpath($absolute) === self::defaultDirectory() ? 0o077 : 0o022;
        if (($mode & (0o170_000 | $permissions)) !== 0o040_000) {
            throw self::untrusted($directory);
        }
        // Check the spelled-out ancestors too, including components walked back by "..".
        self::assertParents($absolute);
    }

    private static function absolutePath(string $path): string
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
        $root = DIRECTORY_SEPARATOR === '\\' ? '~^(?:[a-z]:)?/~i' : '~^/~';

        return preg_match($root, $path) === 1 ? $path : (string) getcwd() . DIRECTORY_SEPARATOR . $path;
    }

    public static function assertFile(string $path): void
    {
        if ((self::trustedMode($path) & 0o170_022) !== 0o100_000) {
            throw self::untrusted($path);
        }
    }

    private static function assertParents(string $path): void
    {
        while (($parent = dirname($path)) !== $path) {
            $mode = self::trustedMode($parent);
            // A sticky, trusted parent such as /tmp prevents other users from replacing trusted children.
            if (($mode & 0o170_000) !== 0o040_000 || ($mode & 0o022) !== 0 && ($mode & 0o1000) === 0) {
                throw self::untrusted($parent);
            }
            $path = $parent;
        }
    }

    private static function trustedMode(string $path): int
    {
        clearstatcache(true, $path);
        set_error_handler(static fn(): bool => true);
        try {
            $entry = lstat($path);
        } finally {
            restore_error_handler();
        }
        if ($entry === false || !in_array($entry['uid'], [0, self::effectiveUser()], true)) {
            throw self::untrusted($path);
        }

        return $entry['mode'];
    }

    private static function effectiveUser(): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        static $user = self::temporaryFileOwner();

        return $user;
    }

    private static function temporaryFileOwner(): int
    {
        $file = tmpfile();
        if ($file === false) {
            throw self::untrusted(sys_get_temp_dir());
        }
        try {
            $stat = fstat($file);
            if ($stat === false) {
                throw self::untrusted(sys_get_temp_dir());
            }

            return $stat['uid'];
        } finally {
            fclose($file);
        }
    }

    private static function untrusted(string $path): \Dapr\Exceptions\Internal\CacheFailure
    {
        return new \Dapr\Exceptions\Internal\CacheFailure(
            "Cannot write actor proxy classes or safely load them from '{$path}': it must exist, not be a symlink, belong to "
            . 'the user PHP runs as or to root, and not be writable by its group or others. Change its permissions '
            . '(chmod go-w) or configure another proxy cache directory.',
        );
    }
}
