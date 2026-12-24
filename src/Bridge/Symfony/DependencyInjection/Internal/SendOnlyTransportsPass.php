<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Takes the `dapr://` transports out of `messenger:consume --all`, as Messenger does with `sync://`. The value of an environment
 * variable is not known when the container is built, so a DSN from there is not recognized.
 *
 * @internal
 */
final readonly class SendOnlyTransportsPass implements CompilerPassInterface
{
    private const string TAG = 'messenger.receiver';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            $definition = $container->getDefinition($id);
            // @mago-expect analysis:mixed-assignment — definition arguments are untyped; checked right below
            $dsn = $container->getParameterBag()->resolveValue($definition->getArguments()[0] ?? null);
            if (!is_string($dsn) || !str_starts_with($dsn, 'dapr://')) {
                continue;
            }
            /** @var list<array<string, mixed>> $tags */
            $tags = $definition->getTag(self::TAG);
            $definition->clearTag(self::TAG);
            foreach ($tags as $tag) {
                $definition->addTag(self::TAG, ['is_consumable' => false] + $tag);
            }
        }
    }
}
