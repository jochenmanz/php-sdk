<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Bridge\Symfony\DaprBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

/** Actor whose short class name differs from its Dapr type, to tell a configured `type` from the default. */
#[\Dapr\Actors\Attributes\ActorInterface]
interface SymfonyBridgeActorApi
{
    public function run(): string;
}

final class SymfonyBridgeActor extends AbstractActor implements SymfonyBridgeActorApi
{
    #[\Override]
    public function getType(): string
    {
        return 'Bridge';
    }

    /** Answers the id the sidecar addressed, as the core decoded it from the request path. */
    public function run(): string
    {
        return $this->getId();
    }
}

final class SymfonyPlainActor extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'Plain';
    }
}

/** Records the topic deliveries that reach it, so a test can follow a request into a service. */
final class SymfonyRecordingTopicHandler implements TopicHandler
{
    /** @var list<TopicEvent> */
    public array $received = [];

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->received[] = $event;

        return DeliveryStatus::SUCCESS;
    }
}

final class SymfonyRecordingBindingHandler implements InputBindingHandler
{
    /** @var list<BindingEvent> */
    public array $received = [];

    #[\Override]
    public function handle(BindingEvent $event): mixed
    {
        $this->received[] = $event;

        return null;
    }
}

final class SymfonyRecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $received = [];

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->received[] = $event;
    }
}

/**
 * A real HttpKernel kernel that loads `DaprBundle` and compiles and dumps its container, as an application does.
 *
 * Every instance needs its own environment name: the dumped container class is named after it.
 */
final class SymfonyBridgeKernel extends Kernel
{
    private static int $instances = 0;

    /**
     * @param array<string, mixed> $daprConfig the `dapr:` block
     * @param null|Closure(ContainerBuilder): void $services extra services of the application
     */
    public function __construct(
        private readonly array $daprConfig,
        private readonly ?Closure $services = null,
    ) {
        parent::__construct('bridge' . ++self::$instances, true);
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
            $container->register('app.topic_handler', SymfonyRecordingTopicHandler::class);
            $container->register('app.binding_handler', SymfonyRecordingBindingHandler::class);
            $container->register('app.job_handler', SymfonyRecordingJobHandler::class);
            $container->register('app.any_job_handler', SymfonyRecordingJobHandler::class);
            ($this->services)?->__invoke($container);
        });
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    #[\Override]
    public function getCacheDir(): string
    {
        $temporary = realpath(sys_get_temp_dir()) ?: throw new \RuntimeException('Cannot resolve the test temp directory.');
        return $temporary . '/dapr-bridge-kernel-' . getmypid() . '/' . $this->environment;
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
        // Only an empty parent goes: another kernel of this run may still be using it.
        @rmdir(dirname($this->getCacheDir()));
    }
}

/** An application controller that would shadow some of the Dapr routes if it came first. */
final class SymfonyAppPageController
{
    public function __invoke(string $page): \Symfony\Component\HttpFoundation\Response
    {
        return new \Symfony\Component\HttpFoundation\Response("app page {$page}");
    }
}

/**
 * A micro kernel with FrameworkBundle and `DaprBundle` that imports the Dapr routes the way an application does:
 * `$routes->import('.', 'dapr')`. `framework.test` exposes the private services through `test.service_container`.
 */
final class SymfonyFrameworkKernel extends Kernel
{
    use \Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;

    private static int $instances = 0;

    /**
     * @param array<string, mixed> $daprConfig the `dapr:` block
     */
    public function __construct(
        private readonly array $daprConfig,
    ) {
        parent::__construct('framework' . ++self::$instances, true);
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        return [new \Symfony\Bundle\FrameworkBundle\FrameworkBundle(), new DaprBundle()];
    }

    protected function configureContainer(\Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
        ]);
        $container->extension('dapr', $this->daprConfig);

        $services = $container->services();
        // FrameworkBundle's default logger writes every matched route to stderr.
        $services->set('logger', NullLogger::class);
        $services->set('app.topic_handler', SymfonyRecordingTopicHandler::class);
        $services->set('app.binding_handler', SymfonyRecordingBindingHandler::class);
        $services->set('app.job_handler', SymfonyRecordingJobHandler::class);
        $services->set('app.any_job_handler', SymfonyRecordingJobHandler::class);
        $services->set(SymfonyAppPageController::class, SymfonyAppPageController::class)->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(\Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void
    {
        // The application's catch-all comes first; the Dapr routes must still win for the paths they own.
        $routes->add('app_page', '/{page}')->controller(SymfonyAppPageController::class);
        $routes->import('.', 'dapr');
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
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
        // Only an empty parent goes: another kernel of this run may still be using it.
        @rmdir(dirname($this->getCacheDir()));
    }
}
