# 04 Plain-PHP host and integration fixture

Spec: [B6](../spec.md#b6-plain-php-host), the fixture part of [B9](../spec.md#b9-retiring-examplesappphp), and
completion criteria 4 and 9.

Depends on: 01, 02, 03.

## Outcome

Two hosts move to `DaprAppHandler`. Both use only the library and a small fallback for their own routes.

- `examples/frameworkless/index.php` is the demonstrable plain-PHP host.
- `tests/integration/app.php` is the integration fixture.

The integration suite now proves the sidecar contract end to end. `examples/App.php` still exists for the other
examples until ticket 05.

## Acceptance

- `examples/frameworkless/index.php` follows B6:
  - one actor, one topic handler, one bulk subscription, one input binding, one named job, and a `GET /` fallback
  - a request built from globals and emitted with `Dapr\AppCallback\SapiEmitter`
  - no php-di, no `Dapr\Examples\*`, under about 80 lines excluding the actor class
  - process-level error-handling policy stays a host concern and may stay in the file, as today
- A unit-suite test starts `php -S 127.0.0.1:<free port> examples/frameworkless/index.php`, asserts every response
  in completion criterion 4, then stops the server. It skips, rather than fails, when it cannot start the server or
  bind a port. No sidecar is needed, because none of these endpoints calls out.
- `tests/integration/app.php`:
  - is built with `DaprAppBuilder`
  - registers `SimpleActor`, the `test_topic` subscription with a handler, a bulk-enabled subscription on a second
    topic, the `cron` binding and a job handler
  - keeps `/test/*`, `/do_tests`, `/say_something` and `/test_json` in a fallback
- New integration assertions, each reachable through `/do_tests` and a phpunit integration test:
  - an actor reminder and a timer fired. The actor records the callbacks, for example in actor state or a temp file,
    and the test polls with a bounded wait like the existing pub/sub test.
  - a bulk-subscribed publish reached the handler
  - the `cron` binding reached its handler through the library route
  - a job scheduled with `JobsHandler` (`dueTime` a few seconds out) called back with its data
- The `.devcontainer` compose setup gets any component needed for the bulk topic. The Redis pubsub already present
  should do.

## Verification

- Locally: the unit suite, including the built-in-server test, plus `composer lint` and `composer analyze`. Run
  `php -l` on both hosts.
- CI-only (`integration.yml`, and the `integration-tests` job in `php.yml`): the integration suite against Dapr 1.19.
  This is the only proof that the sidecar accepts discovery and config and that real reminder, timer, bulk, binding
  and job callbacks arrive. Report the CI run when it exists. Note that `integration.yml` only triggers for `main`.

## Done when

Both hosts run on the library handler, the local suite is green, and the new integration tests exist and are wired
into `/do_tests`. The CI run is the coordinator's follow-up.

## Notes

- The integration readiness probe asks the fixture, which calls the sidecar's `/v1.0/healthz` with a short timeout.
  Per the dapr `release-1.19` source, that endpoint answers `204` only once placement and the scheduler watch are
  ready, and the Jobs API waits up to 30 seconds for scheduler clients. Sources are listed in the spec's Sources.
- This ticket changed `RouteTemplate`: literal segments match percent-decoded. The break is listed in spec B11 and
  carried into the readme Upgrading section by ticket 05.
