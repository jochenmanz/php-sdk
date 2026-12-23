<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Actors\Internal\ProxyClass;
use Dapr\Exceptions\CacheFailure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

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
     * @return list<string> no classes to preload: opcache picks the proxy files up when they are required
     */
    #[\Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        try {
            ProxyClass::warm($this->interfaces, $this->proxyCacheDir);
        } catch (CacheFailure $failure) {
            // Normal in debug mode, whose cache anyone may write to. Elsewhere the app still works if it has a writable
            // temporary directory at run time, so this is no reason to fail the build
            $this->logger->warning('Actor proxies are not warmed up, each is generated on first use: {message}', [
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }

        return [];
    }
}
