<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Closure;
use Dapr\Actors\Internal\ProxyCache;
use Dapr\Actors\Internal\ProxyClass;
use Dapr\Exceptions\Internal\CacheFailure;
use Dapr\Tests\Fixtures\Actors\IFullActor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The files of generated proxies, which PHP executes. The framework bridges create them with `ProxyClass::warm()`. */
/** PHP keeps a proxy class once it is loaded, so no other test may use this one. */
interface OnlyHereActorApi
{
    public function ping(): void;
}

final class ProxyCacheTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/dapr-proxy-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0o755);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ([...(glob("{$this->directory}/*/*") ?: []), ...(glob("{$this->directory}/*") ?: [])] as $path) {
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->directory);
    }

    public function testAWarmedProxyIsUsedAgainUntilItsInterfaceChanges(): void
    {
        $name = 'IProxyVersioned' . bin2hex(random_bytes(4));
        $source = "{$this->directory}/{$name}.php";
        file_put_contents($source, "<?php interface {$name} { public function a(): int; }");
        touch($source, 1_700_000_000);
        require $source;
        $cache = "{$this->directory}/cache";

        [$first] = ProxyClass::warm([$name], $cache);
        self::assertSame(0o644, fileperms($first) & 0o777, 'the web server may run as another user');
        self::assertSame([$first], ProxyClass::warm([$name], $cache));

        // A deployment may replace a file without changing its time.
        file_put_contents($source, "<?php interface {$name} { public function a(): int; public function b(): int; }");
        touch($source, 1_700_000_000);
        self::assertNotSame([$first], ProxyClass::warm([$name], $cache));
    }

    /** @return iterable<string, array{Closure(string): string}> */
    public static function unsafePlaces(): iterable
    {
        yield 'file that others can write' => [static function (string $directory): string {
            [$file] = ProxyClass::warm([IFullActor::class], $directory);
            chmod($file, 0o646);

            return $directory;
        }];
        yield 'directory that others can write' => [static function (string $directory): string {
            mkdir("{$directory}/open");
            chmod("{$directory}/open", 0o777);

            return "{$directory}/open";
        }];
        yield 'path through a symlink' => [static function (string $directory): string {
            mkdir("{$directory}/target");
            symlink("{$directory}/target", "{$directory}/alias");

            return "{$directory}/alias/../target";
        }];
        yield 'no directory' => [static function (string $directory): string {
            touch("{$directory}/file");

            return "{$directory}/file/proxies";
        }];
        yield 'directory that this user cannot write' => [static function (string $directory): string {
            mkdir("{$directory}/closed", 0o500);

            return "{$directory}/closed";
        }];
    }

    /** @param Closure(string): string $prepare */
    #[DataProvider('unsafePlaces')]
    public function testCodeIsNeitherWrittenToNorLoadedFromAnUnsafePlace(Closure $prepare): void
    {
        $place = $prepare($this->directory);

        $this->expectException(CacheFailure::class);
        ProxyClass::warm([IFullActor::class], $place);
    }

    public function testAnUnusableDirectoryGivesWayToAPrivateOne(): void
    {
        touch("{$this->directory}/file");
        $class = ProxyClass::for(OnlyHereActorApi::class, "{$this->directory}/file/proxies");
        $directory = dirname((string) new ReflectionClass($class)->getFileName());

        self::assertSame(ProxyCache::defaultDirectory(), $directory);
        self::assertSame(0o700, fileperms($directory) & 0o777);
    }
}
