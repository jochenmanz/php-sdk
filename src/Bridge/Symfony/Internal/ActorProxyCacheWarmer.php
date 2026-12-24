<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal;

use Dapr\Actors\Internal\ProxyClass;
use Dapr\Exceptions\Internal\CacheFailure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * @internal
 */
final readonly class ActorProxyCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param list<class-string> $interfaces
     */
    public function __construct(
        private array $interfaces,
        private string $proxyCacheDir,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    #[\Override]
    public function isOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string> no classes to preload; OPcache compiles proxy files on first require
     */
    #[\Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        try {
            ProxyClass::warm($this->interfaces, $this->proxyCacheDir);
        } catch (CacheFailure $failure) {
            // Expected in debug mode where the cache directory is world-writable; runtime falls back to the private
            // temp directory, so do not fail cache warmup.
            $this->logger->warning('Actor proxies not warmed up; each will be generated on first use: {message}', [
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }

        return [];
    }
}
