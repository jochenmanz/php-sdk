<?php

declare(strict_types=1);

use Dapr\Actors\Internal\InternalProxy;
use Dapr\Actors\Internal\ProxyClass;
use PHPUnit\Framework\TestCase;

/** Methods named like nothing the proxy declares, among them names an SDK helper might take. */
interface ProxyClassPlainNames
{
    public function result(): int;

    public function httpMethod(string $name): string;
}

/** The proxy's own public `createReminder()`, with the same signature: the proxy's helper stands for it. */
interface ProxyClassSameSignature
{
    public function createReminder(\Dapr\Actors\Reminder $reminder): void;
}

/** The proxy's own public `init()`, with another signature. */
interface ProxyClassOtherSignature
{
    public function init(): void;
}

/** A method named like the proxy's own protected `invokeRemote()`. */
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
        // A file where the cache directory should be: the proxy cannot be written there
        touch($this->cacheDir);
        try {
            ProxyClass::for(ProxyClassUnwrittenApi::class, $this->cacheDir);
            self::fail('the proxy cannot be written');
        } catch (\Dapr\Exceptions\DaprThrowable $failure) {
            self::assertInstanceOf(\Dapr\Exceptions\CacheFailure::class, $failure);
        } finally {
            unlink($this->cacheDir);
        }
    }
}

/** Only used by the test above, so no earlier test has loaded its proxy. */
interface ProxyClassUnwrittenApi
{
    public function ping(): void;
}
