# ADR 0003: SDK-Owned Object Factory for Actors

- Status: Accepted
- Date: 2026-11-10
- Deciders: SDK maintainers
- Related: adr/0001-library-first-core-and-bootstrap-boundary.md

## Context

`ActorRuntime` and `ActorStateManager` used `DI\FactoryInterface` to build actors, state objects and cache objects.
That tied the actor core to php-di, while the SDK targets plain PHP, Symfony and Laravel hosts.

## Decision

The core owns a small contract, `Dapr\Actors\ObjectFactory::make(class, parameters)`, and ships a default,
`ConstructorObjectFactory`. The default calls constructors directly. It fills parameters from the runtime arguments
(state objects and `id`), then from services registered by class name, then from default values. It does not autowire
recursively. A frameworkless app needs no container.

Container hosts plug in an adapter under `src/Bridge`, the only place that may reference a container library:

- php-di: `PhpDiObjectFactory` wraps `DI\FactoryInterface`. `examples/config.php` binds it.
- Laravel: `LaravelObjectFactory` wraps `Container::make($class, $parameters)`, which accepts named runtime arguments.
  `DaprServiceProvider` binds it.
- Symfony: `Psr11ObjectFactory` extends the default and reads typed dependencies from a PSR-11 container. A Symfony
  service cannot take runtime arguments, so the SDK builds the object. `DaprExtension` passes it a service locator
  built from the constructor types of the configured actors, their state classes and the cache class. The locator
  reaches private services and skips types that are not services.

Adapters throw `Dapr\exceptions\ObjectCreationFailed` for container resolution failures, so the runtime does not depend
on any container exception type. `ActorRuntime` still maps every resolution failure to `NotFound`.

## Consequences

- No file under `src/` outside `src/Bridge` references `DI\`.
- A Symfony actor can type-hint only classes and interfaces that exist as services, plus the runtime arguments.
- `composer.json` still lists php-di as a hard requirement. Moving it to `suggest` is a separate task.
