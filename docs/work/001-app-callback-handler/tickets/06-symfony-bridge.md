# 06 Symfony bridge: routes, handler wiring and config defects

Spec: [B7](../spec.md#b7-symfony-bridge), Symfony defects (a)–(d) in [Problem](../spec.md#problem), the
`require-dev`/`suggest` part of [B10](../spec.md#b10-dependencies), and completion criteria 5 and 7.

Depends on: 05. It needs the final registry API and `src/Routes` already removed.

## Outcome

A Symfony app that registers `DaprBundle`, configures `dapr:` and imports the `dapr` routes hosts actors,
subscriptions, bindings and jobs with no hand-written glue. The four Symfony defects are fixed.

## Contracts

- `Dapr\Bridge\HttpFoundation\…` holds the converter between HttpFoundation and PSR-7, both directions. It is shared
  with ticket 07 and uses only `guzzlehttp/psr7` and `symfony/http-foundation`.
- A route loader service of type `dapr` and one bridge controller service.
- The config keys from B7. The `reentrant_config` key is removed and replaced by `reentrancy`.

## Acceptance

- Defect (d): a kernel booted with `DaprBundle` and a `dapr:` config block registers `DaprAppHandler` and the existing
  Dapr services. The test must not register `DaprExtension` by hand.
- Defect (a): `actors: [{class: X, type: Foo}]` gives `ActorConfig::getActorClass('Foo') === X`. An omitted `type`
  gives the short class name.
- Defect (b):
  - integer seconds and ISO 8601 strings both become `DateInterval`
  - `reentrancy: {enabled: true, max_stack_depth: 8}` gives a `ReentrantConfig(8)`, and `/dapr/config` contains
    `reentrancy`
  - invalid values fail when the container is built, with a clear message
- Defect (c): configured subscriptions build, including optional `route`, `metadata`, `dead_letter_topic` and `bulk`.
- The container compiles **and dumps** (`PhpDumper`) with every option set, as `SymfonyActorWiringTest` does today.
- `bindings` and `jobs` (including `'*'`) register on the handler. Handler service IDs resolve lazily through a
  locator-backed `HandlerResolver`, and private handler services work.
- The `dapr` route loader yields one Symfony route per `CallbackRoute`, with the same methods and paths.
- A request through the controller for `GET /dapr/config`, a topic delivery and `POST /job/x` reaches the handler,
  and the response converts back intact.
- Converter round-trip tests cover criterion 7: method, encoded path, query, multi-value headers, raw body, status
  and response headers.
- `examples/symfony` uses the new config and imports the routes. The demo controller's own pub/sub route is either
  kept as a declaration-only subscription or replaced by a handler service.
- `composer.json` `require-dev` gains `symfony/routing` and `symfony/http-foundation` (`^8.1`), and `suggest` is
  updated. `readme.md` gets a Symfony hosting section: bundle registration, config, route import, and a note that
  the routes must stay reachable without app authentication (the sidecar authenticates with `APP_API_TOKEN`).

## Verification

- Unit tests boot a minimal kernel or compile a `ContainerBuilder` through the bundle's own extension, dump it, and
  assert the points above. Run the converter tests and a controller dispatch test.
- The existing `SymfonyActorWiringTest` still passes. It may switch to registering through the bundle.
- The unit suite, `composer validate`, `composer lint` and `composer analyze` are clean.
- CI-only: none. No Symfony integration environment exists. The kernel tests are the proof.

## Done when

Defects (a)–(d) have regression tests, the bridge routes and dispatches, and the docs are updated.
