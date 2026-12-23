<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Helpers\Internal\Environment;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Runtime\Registry;
use InvalidArgumentException;

/**
 * {@see DaprAppHandler} reads the registry once, when it is constructed. Registrations made afterwards do not reach
 * handlers that already exist.
 */
final class AppCallbacks
{
    /** What an invoked method answers to unless it is registered with other HTTP methods. */
    public const array HTTP_METHODS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'];

    /** @var list<TopicRegistration> */
    private array $topics = [];

    /** @var list<BindingRegistration> */
    private array $bindings = [];

    /** @var list<JobRegistration> */
    private array $jobs = [];

    /** @var list<InvocationRegistration> */
    private array $invocations = [];

    private ?Registry $workflows = null;

    private ?string $workflowSecret = null;

    /**
     * Registers a method other apps call through service invocation.
     *
     * The handler is an {@see InvocationHandler}, a closure with the same shape (`fn(InvocationEvent): mixed`), or an
     * identifier for the {@see HandlerResolver}. The sidecar forwards the call to `/{$method}`; `$method` may contain
     * `/` and template segments such as `orders/{id}`.
     *
     * @param non-empty-list<string> $httpMethods
     */
    public function invocation(
        string $method,
        InvocationHandler|Closure|string $handler,
        array $httpMethods = self::HTTP_METHODS,
    ): static {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $this->invocations[] = new InvocationRegistration($method, $httpMethods, new LazyHandler($handler));

        return $this;
    }

    /**
     * Registers a topic subscription.
     *
     * The handler is a {@see TopicHandler}, a closure with the same shape (`fn(TopicEvent): ?DeliveryStatus`), or an
     * identifier for the {@see HandlerResolver}. `null` only declares the subscription: discovery lists it, but its
     * deliveries are not routed by the handler and go to the fallback.
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $lazy = $handler === null ? null : new LazyHandler($handler);
        $this->topics[] = new TopicRegistration($subscription, $lazy);

        return $this;
    }

    /**
     * Registers a handler class for every topic its {@see Subscription} attributes name. The {@see HandlerResolver}
     * builds it when the first event arrives. A {@see self::topic()} for the same handler, component and topic takes the
     * attribute's place, whichever is registered first.
     *
     * @param class-string<TopicHandler> $handler
     * @param string|null $id what the resolver knows the handler by, if not its class name
     *
     * @throws InvalidArgumentException when the class is no topic handler or declares no topic
     */
    public function subscriber(string $handler, ?string $id = null): static
    {
        foreach (Subscription::declaredBy($handler) as $subscription) {
            $this->topics[] = new TopicRegistration($subscription, new LazyHandler($id ?? $handler), declared: true);
        }

        return $this;
    }

    /**
     * Registers an input binding.
     *
     * The handler is an {@see InputBindingHandler}, a closure with the same shape (`fn(BindingEvent): mixed`), or an
     * identifier for the {@see HandlerResolver}. The sidecar probes and calls the binding at `$route`, which must match
     * the component's `route` metadata. It defaults to `'/' . $name`, the path the sidecar uses without one. The
     * sidecar accepts a route without a leading slash, so one is added here: `cron` and `/cron` are the same route.
     */
    public function binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $lazy = new LazyHandler($handler);
        $route ??= $name;
        $this->bindings[] = new BindingRegistration($name, str_starts_with($route, '/') ? $route : '/' . $route, $lazy);

        return $this;
    }

    /**
     * Registers the handler of the job with this name.
     *
     * The handler is a {@see JobHandler}, a closure with the same shape (`fn(JobEvent): void`), or an identifier for
     * the {@see HandlerResolver}. A name has one handler: {@see DaprAppHandler} rejects a second one when it is built.
     *
     * The name must arrive as one path segment of `/job/{name}`: the sidecar appends it to the path without escaping
     * it. {@see DaprAppHandler} rejects an empty name, `.`, `..` and names containing `/`, `%`, `?`, `#` or a control
     * character when it is built.
     */
    public function job(string $name, JobHandler|Closure|string $handler): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $this->jobs[] = new JobRegistration($name, new LazyHandler($handler));

        return $this;
    }

    public function anyJob(JobHandler|Closure|string $handler): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $this->jobs[] = new JobRegistration(null, new LazyHandler($handler));

        return $this;
    }

    /**
     * Registers the workflows and activities that a {@see \Dapr\Workflow\Runtime\WorkflowWorker} passes on to this app.
     *
     * @param string|null $secret the secret of the worker; `APP_API_TOKEN` when null. Without one the app refuses all work.
     */
    public function workflows(Registry $registry, #[\SensitiveParameter] ?string $secret = null): static
    {
        $this->workflows = $registry;
        $this->workflowSecret = $secret;

        return $this;
    }

    /**
     * @internal
     */
    public function workflowRegistry(): ?Registry
    {
        return $this->workflows;
    }

    /**
     * @internal
     */
    public function workflowSecret(): ?string
    {
        $secret = $this->workflowSecret ?? Environment::get('APP_API_TOKEN');

        return $secret === '' ? null : $secret;
    }

    /**
     * The registered subscriptions as the configuration object that apps can inject.
     *
     * @internal used by the framework bridges
     */
    public function pubSubConfiguration(string $default): PubSubConfiguration
    {
        return new PubSubConfiguration($default, array_map(
            static fn(TopicRegistration $topic): Subscription => $topic->subscription,
            $this->topics(),
        ));
    }

    /**
     * @return list<TopicRegistration>
     *
     * @internal
     */
    public function topics(): array
    {
        return array_values(array_filter(
            $this->topics,
            fn(TopicRegistration $topic): bool => !array_any($this->topics, $topic->isReplacedBy(...)),
        ));
    }

    /**
     * @return list<BindingRegistration>
     *
     * @internal
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * @return list<JobRegistration>
     *
     * @internal
     */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /**
     * @return list<InvocationRegistration>
     *
     * @internal
     */
    public function invocations(): array
    {
        return $this->invocations;
    }
}
