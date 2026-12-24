<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony;

use Dapr\Bridge\Symfony\DependencyInjection\Internal\DeclaredSubscriptionsPass;
use Dapr\Bridge\Symfony\DependencyInjection\Internal\SendOnlyTransportsPass;
use Dapr\Bridge\Symfony\DependencyInjection\Internal\ValidateActorDependenciesPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Registers the Dapr services. It extends {@see Bundle} rather than `AbstractBundle`: `AbstractBundle` replaces the
 * bundle's extension with one that calls the bundle's own `loadExtension()`, so a
 * {@see DependencyInjection\DaprExtension} next to it would never run. `Bundle` finds that class by convention.
 */
final class DaprBundle extends Bundle
{
    #[\Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new DeclaredSubscriptionsPass());
        // Before Messenger's own pass reads the tags
        $container->addCompilerPass(new SendOnlyTransportsPass(), priority: 100);
        // Decoration and invalid locator references are resolved during optimization.
        $container->addCompilerPass(new ValidateActorDependenciesPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }
}
