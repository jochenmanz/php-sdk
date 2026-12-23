<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Internal\InternalProxy;
use Dapr\Actors\Internal\ProxyClass;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

interface ProxyClassPlainNames
{
    public function result(): int;

    public function httpMethod(string $name): string;
}

interface ProxyClassSameSignature
{
    public function createReminder(\Dapr\Actors\Reminder $reminder): void;
}

interface ProxyClassOtherSignature
{
    public function init(): void;
}

interface ProxyClassCollidingName
{
    public function invokeRemote(): void;
}

final class ProxyClassTest extends TestCase
{
    private string $cacheDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/dapr-proxy-class-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->cacheDir)) {
            rmdir($this->cacheDir);
        }
    }

    public function testGeneratesEveryMethodOfAnInterfaceWhoseNamesTheProxyDoesNotUse(): void
    {
        $class = ProxyClass::for(ProxyClassPlainNames::class, $this->cacheDir);

        self::assertTrue(is_subclass_of($class, InternalProxy::class));
        self::assertTrue(is_subclass_of($class, ProxyClassPlainNames::class));
        self::assertSame($class, new ReflectionMethod($class, 'result')->getDeclaringClass()->getName());
        self::assertSame($class, new ReflectionMethod($class, 'httpMethod')->getDeclaringClass()->getName());
    }

    public function testRefusesAnInterfaceMethodNamedLikeOneTheProxyUsesItself(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invokeRemote()');

        ProxyClass::for(ProxyClassCollidingName::class, $this->cacheDir);
    }

    public function testAPublicProxyMethodStandsForAnInterfaceMethodOnlyWithTheSameSignature(): void
    {
        $class = ProxyClass::for(ProxyClassSameSignature::class, $this->cacheDir);
        self::assertTrue(is_subclass_of($class, ProxyClassSameSignature::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('init()');
        ProxyClass::for(ProxyClassOtherSignature::class, $this->cacheDir);
    }

    public function testAProxyCacheThatCannotBeWrittenFailsWithADaprThrowable(): void
    {
        // Run in a separate process so its temporary directory (and private proxy directory) is also unusable.
        touch($this->cacheDir);
        $script = <<<'PHP'
            require $argv[1];
            interface UnwrittenApi { public function ping(): void; }
            try {
                \Dapr\Actors\Internal\ProxyClass::for(UnwrittenApi::class, $argv[2]);
            } catch (\Dapr\Exceptions\CacheFailure $failure) {
                exit(str_contains($failure->getMessage(), $argv[2]) ? 0 : 2);
            }
            exit(1);
            PHP;
        try {
            $output = [];
            exec(implode(' ', array_map(escapeshellarg(...), [
                PHP_BINARY,
                '-d',
                "sys_temp_dir={$this->cacheDir}",
                '-r',
                $script,
                '--',
                dirname(__DIR__, 3) . '/vendor/autoload.php',
                $this->cacheDir,
            ])) . ' 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
        } finally {
            unlink($this->cacheDir);
        }
    }
}
