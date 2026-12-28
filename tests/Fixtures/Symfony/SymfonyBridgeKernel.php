<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use Closure;
use Dapr\Bridge\Symfony\DaprBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A real HttpKernel kernel that loads `DaprBundle` and compiles and dumps its container, as an application does.
 *
 * Every instance needs its own environment name: the dumped container class is named after it.
 */
final class SymfonyBridgeKernel extends Kernel
{
    use TemporaryKernel;

    private static int $instances = 0;

    /**
     * @param array<string, mixed> $daprConfig
     * @param null|Closure(ContainerBuilder): void $services
     */
    public function __construct(
        private readonly array $daprConfig,
        private readonly ?Closure $services = null,
        bool $debug = true,
    ) {
        parent::__construct('bridge' . ++self::$instances, $debug);
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        return [new DaprBundle()];
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('dapr', $this->daprConfig);
            $container->register(LoggerInterface::class, NullLogger::class);
            $container->register('app.topic_handler', RecordingTopicHandler::class);
            $container->register('app.binding_handler', RecordingBindingHandler::class);
            $container->register('app.job_handler', RecordingJobHandler::class);
            $container->register('app.any_job_handler', RecordingJobHandler::class);
            ($this->services)?->__invoke($container);
        });
    }
}
