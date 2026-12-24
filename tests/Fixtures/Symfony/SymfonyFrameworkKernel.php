<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use Closure;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Bridge\Symfony\DaprBundle;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Testing\FakeSidecar;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

final class SymfonyFrameworkKernel extends Kernel
{
    use \Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;

    private static int $instances = 0;

    /**
     * @param array<string, mixed> $daprConfig
     * @param null|Closure(ContainerBuilder): void $services
     */
    public function __construct(
        private readonly array $daprConfig,
        private readonly ?Closure $services = null,
    ) {
        parent::__construct('framework' . ++self::$instances, true);
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        return [new \Symfony\Bundle\FrameworkBundle\FrameworkBundle(), new DaprBundle()];
    }

    protected function configureContainer(
        \Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container,
        LoaderInterface $loader,
        ContainerBuilder $builder,
    ): void {
        ($this->services)?->__invoke($builder);
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
            'cache' => ['pools' => [
                'app.prices' => ['adapter' => 'cache.adapter.psr6', 'provider' => DaprCachePool::class, 'tags' => true, 'public' => true],
            ]],
        ]);
        $container->extension('dapr', $this->daprConfig);

        $services = $container->services();
        // FrameworkBundle's default logger writes every matched route to stderr.
        $services->set('logger', NullLogger::class);
        $services->set(FakeSidecar::class);
        $services->alias(SidecarTransport::class, FakeSidecar::class);
        $services->set('app.topic_handler', RecordingTopicHandler::class);
        $services->set('app.binding_handler', RecordingBindingHandler::class);
        $services->set('app.job_handler', RecordingJobHandler::class);
        $services->set('app.any_job_handler', RecordingJobHandler::class);
        $services->set(SymfonyAppPageController::class, SymfonyAppPageController::class)->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(\Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void
    {
        $routes->add('app_page', '/{page}')->controller(SymfonyAppPageController::class);
        $routes->import('.', 'dapr');
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    #[\Override]
    public function getCacheDir(): string
    {
        $temporary = realpath(sys_get_temp_dir()) ?: throw new \RuntimeException('Cannot resolve the test temp directory.');
        return $temporary . '/dapr-framework-kernel-' . getmypid() . '/' . $this->environment;
    }

    #[\Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }

    public function cleanUp(): void
    {
        $this->shutdown();
        new Filesystem()->remove($this->getCacheDir());
        // Remove the parent directory only if empty; another kernel in this run may still use it.
        @rmdir(dirname($this->getCacheDir()));
    }
}
