<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\Actors\IFullActor;
use Dapr\Tests\Fixtures\Actors\IMultiArgumentActor;
use ReflectionClass;

final class ProxyCacheTest extends DaprTests
{
    public function testAWarmedProxyIsAReadableFileThatIsUsedAgain(): void
    {
        $dir = self::proxyTestDirectory();
        $mask = umask(0o022);
        try {
            $files = \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $dir);

            self::assertCount(1, $files);
            self::assertFileExists($files[0]);
            self::assertSame(0o755, fileperms($dir) & 0o777);
            self::assertSame(0o644, fileperms($files[0]) & 0o777);
            self::assertSame($files, \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $dir));
        } finally {
            umask($mask);
            array_map(unlink(...), glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testProxyWarmupRejectsAnUnsafeCacheFile(): void
    {
        $directory = self::proxyTestDirectory();
        [$file] = \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory);
        try {
            chmod($file, 0o666);
            $this->expectException(\RuntimeException::class);
            \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory);
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testProxyWarmupAcceptsEquivalentDirectorySpellings(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory);
        try {
            [$file] = \Dapr\Actors\Internal\ProxyClass::warm(
                [IFullActor::class],
                $directory . '/./../' . basename($directory) . '//cache',
            );

            self::assertFileExists($file);
            self::assertSame($directory . '/cache', realpath(dirname($file)));
        } finally {
            array_map(unlink(...), glob($directory . '/cache/*') ?: []);
            if (is_dir($directory . '/cache')) {
                rmdir($directory . '/cache');
            }
            rmdir($directory);
        }
    }

    public function testProxyWarmupRejectsASymlinkBeforeAParentComponent(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory . '/target', 0o755, true);
        mkdir($directory . '/cache');
        symlink($directory . '/target', $directory . '/alias');
        try {
            $this->expectException(\RuntimeException::class);
            \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory . '/alias/../cache');
        } finally {
            unlink($directory . '/alias');
            rmdir($directory . '/cache');
            rmdir($directory . '/target');
            rmdir($directory);
        }
    }

    public function testProxyWarmupCreatesAnAliasedDefaultDirectoryWithPrivatePermissions(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory);
        $script = <<<'PHP'
            require $argv[1];
            interface DefaultCacheActor { public function get(): int; }
            $directory = \Dapr\Actors\Internal\ProxyCache::defaultDirectory();
            $alias = dirname($directory) . '/./' . basename($directory);
            [$aliased] = \Dapr\Actors\Internal\ProxyClass::warm([DefaultCacheActor::class], $alias);
            [$canonical] = \Dapr\Actors\Internal\ProxyClass::warm([DefaultCacheActor::class], $directory);
            exit((fileperms($directory) & 0777) === 0700 && realpath($aliased) === realpath($canonical) ? 0 : 1);
            PHP;
        try {
            $command =
                escapeshellarg(PHP_BINARY)
                . ' -d '
                . escapeshellarg('sys_temp_dir=' . $directory)
                . ' -r '
                . escapeshellarg($script)
                . ' '
                . escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php')
                . ' 2>&1';
            exec($command, $output, $status);

            self::assertSame(0, $status, implode("\n", $output));
        } finally {
            foreach (glob($directory . '/dapr-actor-proxies-*', GLOB_ONLYDIR) ?: [] as $cache) {
                array_map(unlink(...), glob($cache . '/*') ?: []);
                rmdir($cache);
            }
            rmdir($directory);
        }
    }

    private static function proxyTestDirectory(): string
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        return $temporary . '/dapr-proxy-test-' . bin2hex(random_bytes(8));
    }

    public function testTheProxyCacheKeyFollowsTheInterfaceContentsNotItsTimestamp(): void
    {
        $file = sys_get_temp_dir() . '/dapr-proxy-iface-' . bin2hex(random_bytes(4)) . '.php';
        $name = 'IProxyVersioned' . bin2hex(random_bytes(4));
        try {
            file_put_contents($file, "<?php interface {$name} { public function a(): int; }");
            touch($file, 1_700_000_000);
            require $file;
            $reflection = new \ReflectionClass($name);
            $before = \Dapr\Actors\Internal\ProxyCache::version($reflection, '1');

            file_put_contents($file, "<?php interface {$name} { public function a(): int; public function b(): int; }");
            touch($file, 1_700_000_000);
            clearstatcache();

            self::assertNotSame($before, \Dapr\Actors\Internal\ProxyCache::version($reflection, '1'));
            self::assertNotSame($before, \Dapr\Actors\Internal\ProxyCache::version($reflection, '2'));
        } finally {
            @unlink($file);
        }
    }

    public function testAnUnwritableProxyDirectoryGivesWayToThePrivateOne(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'not-a-dir');
        try {
            $class = \Dapr\Actors\Internal\ProxyClass::for(IMultiArgumentActor::class, $file . '/proxies');
            self::assertSame(
                \Dapr\Actors\Internal\ProxyCache::defaultDirectory(),
                dirname((string) new ReflectionClass($class)->getFileName()),
            );
        } finally {
            unlink($file);
        }
    }

    public function testAnUpdateOfTheSdkThatGeneratesOtherProxiesDoesNotUseTheOldFiles(): void
    {
        $interface = new \ReflectionClass(IFullActor::class);

        self::assertNotSame(
            \Dapr\Actors\Internal\ProxyCache::version($interface, '1'),
            \Dapr\Actors\Internal\ProxyCache::version($interface, '2'),
        );
    }
}
