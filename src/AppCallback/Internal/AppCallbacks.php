<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\InvocationHandler;
use Dapr\AppCallback\JobHandler;
use Dapr\AppCallback\TopicHandler;
use Dapr\Helpers\Internal\Environment;
use Dapr\Helpers\Internal\Secret;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use InvalidArgumentException;

/**
 * What the app has registered to receive: {@see DaprAppBuilder} and the framework bridges fill it.
 *
 * {@see DaprAppHandler} snapshots this registry once on construction; later registrations do not affect existing
 * handlers.
 *
 * @internal
 */
final class AppCallbacks
{
    /** HTTP methods of an invoked method that names none. */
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
     * @param non-empty-list<string> $httpMethods
     */
    public function invocation(
        string $method,
        InvocationHandler|Closure|string $handler,
        array $httpMethods = self::HTTP_METHODS,
    ): void {
        $this->invocations[] = new InvocationRegistration($method, $httpMethods, new LazyHandler($handler));
    }

    /**
     * @param TopicHandler|Closure|string|null $handler `null` to declare the subscription for discovery only
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): void
    {
        $lazy = $handler === null ? null : new LazyHandler($handler);
        $this->topics[] = new TopicRegistration($subscription, $lazy);
    }

    /**
     * Registers a handler class for the topics that its {@see Subscription} attributes name.
     *
     * @param class-string<TopicHandler> $handler
     * @param string|null $id resolver identifier when different from the class name
     *
     * @throws InvalidArgumentException when `$handler` does not implement `TopicHandler` or declares no subscriptions
     */
    public function subscriber(string $handler, ?string $id = null): void
    {
        foreach (TopicRegistration::declaredBy($handler) as $subscription) {
            $this->topics[] = new TopicRegistration($subscription, new LazyHandler($id ?? $handler), declared: true);
        }
    }

    public function binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null): void
    {
        $route ??= $name;
        $this->bindings[] = new BindingRegistration(
            $name,
            str_starts_with($route, '/') ? $route : "/{$route}",
            new LazyHandler($handler),
        );
    }

    public function job(string $name, JobHandler|Closure|string $handler): void
    {
        $this->jobs[] = new JobRegistration($name, new LazyHandler($handler));
    }

    public function anyJob(JobHandler|Closure|string $handler): void
    {
        $this->jobs[] = new JobRegistration(null, new LazyHandler($handler));
    }

    public function workflows(Registry $registry, #[\SensitiveParameter] ?string $secret = null): void
    {
        $this->workflows = $registry;
        $this->workflowSecret = $secret;
    }

    public function workflowRegistry(): ?Registry
    {
        return $this->workflows;
    }

    /**
     * @return Closure(): ?string
     */
    public function workflowSecret(): Closure
    {
        $configured = $this->workflowSecret;
        return static function () use ($configured): ?string {
            $secret = $configured ?? Environment::get('APP_API_TOKEN');

            return $secret === '' ? null : $secret;
        };
    }

    /**
     * @return list<TopicRegistration>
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
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * @return list<JobRegistration>
     */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /**
     * @return list<InvocationRegistration>
     */
    public function invocations(): array
    {
        return $this->invocations;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [...get_object_vars($this), 'workflowSecret' => Secret::hide($this->workflowSecret)];
    }
}
