<?php

declare(strict_types=1);

namespace Fixtures\Laravel;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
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
use Symfony\Component\HttpFoundation\Response;

#[\Dapr\Actors\Attributes\ActorInterface]
interface CounterApi
{
    public function run(): string;
}

final class Counter extends AbstractActor implements CounterApi
{
    #[\Override]
    public function getType(): string
    {
        return 'Bridge';
    }

    public function run(): string
    {
        return $this->getId();
    }
}

final class Cart extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'ShoppingCart';
    }
}

final class RecordingTopicHandler implements TopicHandler
{
    public static int $instances = 0;

    /** @var list<TopicEvent> */
    public array $received = [];

    public function __construct()
    {
        ++self::$instances;
    }

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->received[] = $event;

        return DeliveryStatus::SUCCESS;
    }
}

final class RecordingBindingHandler implements InputBindingHandler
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

final class RecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $received = [];

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->received[] = $event;
    }
}

final class FileLoggingJobHandler implements JobHandler
{
    #[\Override]
    public function handle(JobEvent $event): void
    {
        file_put_contents((string) getenv('DAPR_TEST_LOG'), $event->name . "\n", FILE_APPEND);
    }
}

final class RecordingAnyJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $received = [];

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->received[] = $event;
    }
}

final class RejectUnsafeMethods
{
    public function handle(Request $request, Closure $next): mixed
    {
        return $request->isMethodSafe() ? $next($request) : new Response('csrf', 419);
    }
}

final class MarkResponse
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $response->headers->set('X-Marked', 'yes');

        return $response;
    }
}

/** An application controller that would shadow some of the Dapr routes if its route came first; cacheable, unlike a closure. */
final class AppPageController
{
    public function __invoke(string $page): string
    {
        return "app page {$page}";
    }
}

final class AppFormController
{
    public function __invoke(): string
    {
        return 'saved';
    }
}

final class Application extends Container implements CachesRoutes
{
    public bool $routesCached = false;

    /**
     * @param array<string, mixed> $config the whole config repository, such as `['dapr' => [...]]`
     */
    public function __construct(array $config)
    {
        $this->instance('app', $this);
        $this->instance('config', new Repository($config));
        $this->instance('events', new Dispatcher($this));
        $this->instance('router', new Router($this['events'], $this));
        $this->alias('router', Router::class);
        // The bindings Foundation's RoutingServiceProvider adds for closure routes.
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
