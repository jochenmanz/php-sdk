<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Router;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class Application extends Container implements CachesRoutes
{
    public bool $routesCached = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->instance('app', $this);
        $this->instance('config', new Repository($config));
        $this->instance('events', new Dispatcher($this));
        $this->instance('router', new Router($this['events'], $this));
        $this->alias('router', Router::class);
        $this->singleton(
            CallableDispatcherContract::class,
            static fn(Container $app): CallableDispatcher => new CallableDispatcher($app),
        );
        $this->alias('request', Request::class);
        $this->instance(LoggerInterface::class, new NullLogger());
    }

    public function router(): Router
    {
        return $this['router'];
    }

    #[\Override]
    public function routesAreCached(): bool
    {
        return $this->routesCached;
    }

    #[\Override]
    public function getCachedRoutesPath(): string
    {
        return sys_get_temp_dir() . '/routes-v7.php';
    }

    public function configPath(string $path = ''): string
    {
        return sys_get_temp_dir() . '/config/' . $path;
    }

    public function handle(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->instance('request', $request);

        return $this['router']->dispatch($request);
    }

    public function send(
        string $method,
        string $uri,
        string $body = '',
        string $contentType = '',
    ): \Symfony\Component\HttpFoundation\Response {
        $request = Request::create($uri, $method, content: $body);
        if ($contentType !== '') {
            $request->headers->set('Content-Type', $contentType);
        }

        return $this->handle($request);
    }
}
