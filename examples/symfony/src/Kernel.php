<?php

declare(strict_types=1);

namespace App;

use Dapr\Bridge\Symfony\DaprBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DaprBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import(__DIR__ . '/../config/packages/*.php');
        $container->services()->load('App\\Controller\\', __DIR__ . '/Controller/')
            ->autowire()
            ->autoconfigure()
            ->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__ . '/Controller/', 'attribute');
        // The sidecar's callbacks: actor config and methods, health, discovery, bindings and jobs.
        $routes->import('.', 'dapr');
    }
}
