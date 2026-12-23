<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\AppCallback\Internal\BindingRegistration;
use Dapr\AppCallback\Internal\InvocationRegistration;
use Dapr\AppCallback\Internal\JobRegistration;
use Dapr\AppCallback\Internal\LazyHandler;
use Dapr\AppCallback\Internal\TopicRegistration;
use Dapr\Helpers\Internal\Environment;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use InvalidArgumentException;

/**
 * {@see DaprAppHandler} snapshots this registry once on construction; later registrations do not affect existing
 * handlers.
 */
final class AppCallbacks
{
    /** Default HTTP methods matched by registered invocation handlers. */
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
     * Registers a method callable by other apps through service invocation.
     *
     * Accepts an {@see InvocationHandler}, a matching closure (`fn(InvocationEvent): mixed`), or an identifier for
     * {@see HandlerResolver}. The sidecar forwards requests to `/{$method}`; templates such as `orders/{id}` are
     * supported.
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
     * Accepts a {@see TopicHandler}, a matching closure (`fn(TopicEvent): ?DeliveryStatus`), or an identifier for
     * {@see HandlerResolver}. Pass `null` to declare the subscription for discovery while routing deliveries to the
     * fallback handler.
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $lazy = $handler === null ? null : new LazyHandler($handler);
        $this->topics[] = new TopicRegistration($subscription, $lazy);

        return $this;
    }

    /**
     * Registers a handler class for every topic declared via {@see Subscription} attributes. Instantiated lazily on
     * first event through {@see HandlerResolver}. An explicit {@see self::topic()} for the same handler, component,
     * and topic overrides the attribute regardless of registration order.
     *
     * @param class-string<TopicHandler> $handler
     * @param string|null $id resolver identifier when different from the class name
     *
     * @throws InvalidArgumentException when `$handler` does not implement `TopicHandler` or declares no subscriptions
     */
    public function subscriber(string $handler, ?string $id = null): static
    {
        foreach (Subscription::declaredBy($handler) as $subscription) {
            $this->topics[] = new TopicRegistration($subscription, new LazyHandler($id ?? $handler), declared: true);
        }

        return $this;
    }

    /**
     * Registers an input binding handler.
     *
     * Accepts an {@see InputBindingHandler}, a matching closure (`fn(BindingEvent): mixed`), or an identifier for
     * {@see HandlerResolver}. `$route` must match the component's `route` metadata (defaults to `'/' . $name`).
     * A leading slash is prepended automatically if omitted (`cron` and `/cron` are equivalent).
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
     * Registers a handler for the named job.
     *
     * Accepts a {@see JobHandler}, a matching closure (`fn(JobEvent): void`), or an identifier for
     * {@see HandlerResolver}. {@see DaprAppHandler} rejects duplicate names on build.
     *
     * Because the sidecar appends the job name verbatim to `/job/{name}`, empty names, `.`, `..`, and names
     * containing `/`, `%`, `?`, `#`, or control characters are rejected on build.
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
     * Registers workflows and activities dispatched by a {@see \Dapr\Workflow\WorkflowWorker}.
     *
     * @param string|null $secret shared signing secret (defaults to `APP_API_TOKEN`); if unset, all requests are rejected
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
     * @return \Closure(): ?string
     * @internal
     */
    public function workflowSecret(): \Closure
    {
        $configured = $this->workflowSecret;
        return static function () use ($configured): ?string {
            $secret = $configured ?? Environment::get('APP_API_TOKEN');

            return $secret === '' ? null : $secret;
        };
    }

    /**
     * Returns the registered subscriptions as an injectable configuration object.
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
