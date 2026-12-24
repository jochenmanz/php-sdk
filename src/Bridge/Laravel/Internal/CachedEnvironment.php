<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Dapr\Helpers\Internal\Environment;
use Illuminate\Contracts\Config\Repository;

/**
 * Carries the variables of the SDK in Laravel's configuration cache, because Laravel does not load the `.env` file once the
 * configuration is cached.
 *
 * The environment wins over the cache, which may come from a build that had other values, or none.
 *
 * @internal
 */
final class CachedEnvironment
{
    private const string KEY = 'dapr.environment';

    private const array TOKENS = ['APP_API_TOKEN', 'DAPR_API_TOKEN'];

    /** Each address of the sidecar by the port that says the same in another way. */
    private const array ENDPOINTS = [
        'DAPR_HTTP_PORT' => 'DAPR_HTTP_ENDPOINT',
        'DAPR_GRPC_PORT' => 'DAPR_GRPC_ENDPOINT',
    ];

    private function __construct() {}

    /**
     * @param bool $isCached whether the configuration comes from the cache
     */
    public static function apply(Repository $config, bool $isCached): void
    {
        Environment::fallBackTo([]);
        if (!$isCached) {
            $names = [...self::TOKENS, ...array_keys(self::ENDPOINTS), ...array_values(self::ENDPOINTS)];
            $config->set(self::KEY, array_filter(
                array_combine($names, array_map(Environment::get(...), $names)),
                is_string(...),
            ));

            return;
        }

        /** @var mixed $values */
        $values = $config->get(self::KEY);
        $values = is_array($values) ? $values : [];
        foreach (self::ENDPOINTS as $port => $endpoint) {
            // An endpoint wins over a port, so an old one must not hide the port of the environment.
            if (Environment::get($port) !== null) {
                unset($values[$endpoint]);
            }
        }
        Environment::fallBackTo($values);
    }
}
