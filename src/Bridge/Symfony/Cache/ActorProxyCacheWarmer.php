<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Actors\Internal\ProxyClass;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Writes the actor proxy classes of `dapr.actor_proxies` during `cache:warmup`, so requests only `require` them.
 */
final readonly class ActorProxyCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param list<class-string> $interfaces
     */
    public function __construct(
        private array $interfaces,
        private string $proxyCacheDir,
    ) {}

    #[\Override]
    public function isOptional(): bool
    {
        // Proxies not generated now are written on first use
        return true;
    }

    /**
     * @return list<string> no classes to preload: opcache picks the proxy files up when they are required
     */
    #[\Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        ProxyClass::warm($this->interfaces, $this->proxyCacheDir);

        return [];
    }
}
