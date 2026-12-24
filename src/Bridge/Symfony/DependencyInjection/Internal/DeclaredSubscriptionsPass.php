<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\TopicRegistration;
use Dapr\Bridge\Psr11\Internal\Psr11HandlerResolver;
use Dapr\PubSub\Subscription;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Subscribes the autoconfigured handler services whose class carries the {@see Subscription} attribute.
 *
 * @internal
 */
final readonly class DeclaredSubscriptionsPass implements CompilerPassInterface
{
    public const string TAG = 'dapr.topic_handler';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        $handlers = [];
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            $class = (string) $container
                ->getParameterBag()
                ->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            // Fails the build, not the first event, when the class cannot subscribe
            TopicRegistration::declaredBy($class);
            $container->getDefinition(AppCallbacks::class)->addMethodCall('subscriber', [$class, $id]);
            $handlers[$id] = new Reference($id);
        }

        // @mago-expect analysis:mixed-assignment — definition arguments are untyped; checked right below
        $locator = $container->getDefinition(Psr11HandlerResolver::class)->getArgument('$container');
        if ($locator instanceof ServiceLocatorArgument) {
            $locator->setValues([...$locator->getValues(), ...$handlers]);
        }
    }
}
