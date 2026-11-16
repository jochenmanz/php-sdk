<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Console;

use Dapr\Actors\Internal\ProxyClass;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * `php artisan dapr:proxies`: writes the actor proxy classes of `dapr.actor_proxies` to the proxy cache directory, so
 * requests only `require` them. `php artisan optimize` runs it.
 */
final class GenerateActorProxies extends Command
{
    /** @var string */
    protected $signature = 'dapr:proxies';

    /** @var string */
    protected $description = 'Generate the Dapr actor proxy classes listed in dapr.actor_proxies';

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

        $files = ProxyClass::warm($names, self::directory($config));
        foreach ($files as $file) {
            $this->line("Generated {$file}");
        }

        return self::SUCCESS;
    }

    /**
     * Where the Laravel bridge keeps the generated proxies: `dapr.actor_proxy_cache_dir`, by default
     * `storage/framework/cache/dapr-proxies`.
     */
    public static function directory(Repository $config): string
    {
        /** @var mixed $directory */
        $directory = $config->get('dapr.actor_proxy_cache_dir');

        return is_string($directory) && $directory !== '' ? $directory : storage_path('framework/cache/dapr-proxies');
    }
}
