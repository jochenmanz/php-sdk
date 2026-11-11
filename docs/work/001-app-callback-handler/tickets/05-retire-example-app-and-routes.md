# 05 Retire `examples/App.php` and `src/Routes`

Spec: [B9](../spec.md#b9-retiring-examplesappphp), [B10](../spec.md#b10-dependencies) (require-dev cleanup),
[B11](../spec.md#b11-api-break-policy), and completion criteria 1, 2 and 10 (the plain-PHP and Upgrading parts).

Depends on: 04.

## Outcome

Nothing uses the bespoke example `App` or `src/Routes` any more, and both are gone. The remaining examples run on
`DaprAppHandler`. The router and invoker dev dependencies are dropped. The docs describe the new hosting model and
list every break.

## Acceptance

- Move `examples/pubsub/subscriber.php`, `examples/actor` (`index.php` and its service files) and `examples/secrets`
  to `DaprAppHandler`. Their own routes go into a fallback. Keep the services' behaviour and URLs, because the CI
  `examples` job calls them.
- Delete these:
  - `examples/App.php`, `examples/InvokerParameterResolver.php`, `examples/SapiEmitter.php`
  - `src/Routes/*`, and their registrations in `src/Bridge/Symfony/Resources/config/services.php` and
    `DaprServiceProvider`
  - the `App` wiring in `examples/config.php`, or the whole file if nothing still uses it
  - `tests/AppTest.php` and the `App`-specific parts of `tests/ExampleEnvironmentTest.php`. Each one is deleted only
    when an equivalent `DaprAppHandler` test exists, or is noted as obsolete in the commit message.
  - `Subscriptions`, if ticket 02 replaced it
- Remove `nikic/fast-route`, `php-di/invoker` and `psr/http-server-middleware` from `require-dev`. Update the lock
  file. Check `examples/*/composer.json` for the same packages.
- The completion criterion 2 grep comes back empty.
- `readme.md` gets a "Hosting the app callbacks" section for plain PHP, based on the frameworkless example, and an
  "Upgrading" section listing every break from B11 and its replacement. That includes the route-matching change from
  ticket 04: literal route segments match percent-decoded, so `/t/a%3Ab` and `/t/a:b` are one route and registering
  both is a collision; placeholder decoding is unchanged. The bridges' own sections land in 06 and 07.
- `AGENTS.md`: "Architecture", "Dependency Injection", "Common Patterns" and "Key Dependencies" stop describing
  `src/lib/App.php`/php-di as the core and point to `DaprAppHandler`.
- `update-examples.php` and the example Dockerfiles still work with the changed files. Check that the example images
  no longer copy deleted files.

## Verification

- Unit suite green. The test count changes only by tests removed with `App`; name them in the commit message.
  `composer validate`, `composer lint` and `composer analyze` clean.
- The criterion 2 grep shows no matches.
- CI-only: the `examples` job (actor, secrets) and the integration jobs in `php.yml` build and pass.

## Done when

The deletions, the migrations and the docs are committed together, and the local checks pass.
