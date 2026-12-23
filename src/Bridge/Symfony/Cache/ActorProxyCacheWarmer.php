<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Actors\Internal\ProxyCache;
use Dapr\Actors\Internal\ProxyClass;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

final readonly class ActorProxyCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param list<class-string> $interfaces
     */
    public function __construct(
        private array $interfaces,
        private ?string $proxyCacheDir,
    ) {}

    #[\Override]
    public function isOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string> no classes to preload: opcache picks the proxy files up when they are required
     */
    #[\Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        ProxyClass::warm($this->interfaces, $this->proxyCacheDir ?? ProxyCache::defaultDirectory());

        return [];
    }
}
