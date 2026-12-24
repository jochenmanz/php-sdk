<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Facade;

/**
 * Forgets what belongs to one event, as Laravel's queue worker does between two jobs.
 *
 * @internal
 */
final class FreshServices
{
    private function __construct() {}

    public static function reset(Application $app): void
    {
        $log = $app->make('log');
        if ($log instanceof LogManager) {
            $log->flushSharedContext()->withoutContext();
        }
        if ($app instanceof Container) {
            $app->forgetScopedInstances();
        }
        Facade::clearResolvedInstances();
    }
}
