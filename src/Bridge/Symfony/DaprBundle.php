<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Registers the Dapr services. It extends {@see Bundle} rather than `AbstractBundle`: `AbstractBundle` replaces the
 * bundle's extension with one that calls the bundle's own `loadExtension()`, so a
 * {@see DependencyInjection\DaprExtension} next to it would never run. `Bundle` finds that class by convention.
 */
class DaprBundle extends Bundle {}
