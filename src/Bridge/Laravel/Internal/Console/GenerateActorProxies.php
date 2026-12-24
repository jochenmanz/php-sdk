<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal\Console;

use Dapr\Actors\Internal\ProxyClass;
use Dapr\Exceptions\Internal\CacheFailure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * @internal
 */
final class GenerateActorProxies extends Command
{
    /** @var string */
    protected $signature = 'dapr:proxies';

    /** @var string */
    protected $description = 'Generate Dapr actor proxy classes listed in dapr.actor_proxies';

    public function handle(Repository $config): int
    {
        /** @var mixed $interfaces */
        $interfaces = $config->get('dapr.actor_proxies', []);
        $names = [];
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; each entry is checked below
        foreach (is_array($interfaces) ? $interfaces : [null] as $interface) {
            if (!is_string($interface) || !interface_exists($interface)) {
                $this->error('dapr.actor_proxies must list existing actor interfaces');

                return self::FAILURE;
            }
            $names[] = $interface;
        }

        try {
            $files = ProxyClass::warm($names, self::directory($config));
        } catch (CacheFailure $failure) {
            // App still works at runtime as long as a writable temp directory exists.
            $this->warn("No proxies generated; each will be generated on first use: {$failure->getMessage()}");

            return self::SUCCESS;
        }
        foreach ($files as $file) {
            $this->line("Generated {$file}");
        }

        return self::SUCCESS;
    }

    public static function directory(Repository $config): string
    {
        /** @var mixed $directory */
        $directory = $config->get('dapr.actor_proxy_cache_dir');

        return is_string($directory) && $directory !== '' ? $directory : storage_path('framework/cache/dapr-proxies');
    }
}
