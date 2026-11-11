# 07 Laravel bridge: routes, handler wiring and config defects

Spec: [B8](../spec.md#b8-laravel-bridge), the Laravel defects in [Problem](../spec.md#problem), the
`require-dev`/`suggest` part of [B10](../spec.md#b10-dependencies), and completion criterion 6.

Depends on: 06, for the shared HttpFoundation converter and the config semantics to mirror.

## Outcome

A Laravel app that registers `DaprServiceProvider` hosts actors, subscriptions, bindings and jobs through
auto-registered routes, with the same config semantics as the Symfony bridge.

## Acceptance

- `config('dapr.actors')` as a list of `['class' => X, 'type' => 'Foo']` gives `ActorConfig::getActorClass('Foo')`.
  An omitted type gives the short class name. Today this throws in `ActorConfig::validate()`.
- `actors_config` durations become `DateInterval` (integer seconds or ISO 8601) and `reentrancy` becomes
  `ReentrantConfig`, as in 06. The published `Resources/config/dapr.php` documents the new keys.
- `subscriptions` (with `handler`, `dead_letter_topic` and `bulk`), `bindings` and `jobs` (including `'*'`)
  register on the singleton `DaprAppHandler`. Handlers resolve through the container, lazily.
- On boot with `dapr.routes.enabled` (default `true`), one route is registered per `CallbackRoute`:
  - the target is an invokable bridge controller class (no closures)
  - routes are outside the `web` group, with `dapr.routes.middleware` applied
  - with the flag `false`, no routes are registered
- A request dispatched through the Laravel router for `GET /dapr/config`, a topic delivery and `POST /job/x` reaches
  the handler and returns its response intact.
- `require-dev` gains `illuminate/routing` and `illuminate/http` (`^13.0`), and `suggest` is updated. The existing
  `ServiceProvider` stub in `LaravelProviderTest` goes away if `illuminate/support` is now installed.
- `readme.md` gets a Laravel hosting section: provider, published config, routes flag, and the CSRF/`web`-group note.

## Verification

- Unit tests run the provider against a real `Illuminate\Container\Container` (or `Application`) with a `Router`. They
  assert the registered routes and dispatch requests through the router. `LaravelProviderTest` keeps passing.
- The unit suite, `composer validate`, `composer lint` and `composer analyze` are clean.
- CI-only: none. The router tests are the proof.

## Done when

The Laravel defect regressions and the route and dispatch tests are green, and the docs are updated.
