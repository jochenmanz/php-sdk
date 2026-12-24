# Contributing

The architecture and coding conventions are described in [AGENTS.md](AGENTS.md).

## Tests and static analysis

```bash
composer test          # PHPUnit unit tests
composer test:parallel # the same in two processes; add "-- -j4" for four, or "-- tests/State" for a part
composer lint          # Mago linter
composer analyze       # Mago static analysis
composer format        # Mago formatter
composer test:coverage # Writes coverage.xml (requires Xdebug or PCOV)
```

## The public API

Unless it is marked `@internal`, applications may rely on every class outside an `Internal` namespace, its public members, the
protected members of classes that they may extend, and the settings: environment variables, the configuration of the Symfony bundle and of Laravel, and the options of
their commands. Within 2.x these can be added but not removed or changed, so add one only when an application needs it.

- **`Internal`:** what applications do not need goes into an `Internal` namespace, or gets `@internal` if it has to stay where it is.
  It may change in any release.
- **`@experimental`:** marks what depends on an alpha API of Dapr or on the scheduler. It may change in a 2.x version; mention that
  in the changelog.

[API stability](docs/client.md#api-stability) tells users the same.

## Mutation testing

[Infection](https://infection.github.io) changes the code in small ways and runs the tests that cover it. If a test fails,
the change (a mutant) is detected. The score is the share of detected mutants.

```bash
composer mutation:changed      # only the lines that differ from origin/main
composer mutation              # everything, area by area: takes three to four hours with -j2
composer mutation -- State -j2 # one area (a folder of src/) with two processes
```

All three need PCOV or Xdebug. The first ignores new files until you `git add` them, and renamed files unless you run `git
config diff.renames false`. CI runs it for pull requests: the log lists every surviving mutant, and the first ten on tested
lines are warnings in the diff. The second prints the scores and fails if one is more than two points below
`scripts/mutation-baseline.json`. A lower score is fine if you removed tests that only described internals: say so in the pull
request, and write the new scores to that file with `--record`.

The score is a hint where to look, not a goal, and CI requires no minimum. A surviving mutant is a diff that no test noticed;
the script lists them in `var/infection/<area>.txt`. Ask whether a user or the business would notice if the diff were real:

- **Yes:** add a test one level above the changed code, at the seam that callers use. It checks input and output, or the
  outcome, and still passes when someone rewrites the code below it.
- **No**, for example a log text or a cast of a value that has that type already: leave it alone, or remove code that does
  nothing. A test of how a function works inside only describes the code and breaks with every change.

"Not covered" means that no unit test runs the line. Some code runs only in the integration tests or with Swoole.

## Maintainability

CI also runs `bca check` from [big-code-analysis](https://github.com/dekobon/big-code-analysis) (version 2.6.0). It fails when
a function, class or file exceeds a limit in `bca.toml`, or when one that did so before gets worse. Such older cases are
listed in `.bca-baseline.toml`.

If the check fails, simplify or split the code. After an improvement or a rename, update the list with
`bca check --write-baseline` and check its diff before you commit it: apart from renames, entries may only disappear or get
lower. `bca report -p src` shows the hotspots, and `bca metrics <file>` everything about one file. The
[releases](https://github.com/dekobon/big-code-analysis/releases) include the tool for all platforms.

## Versions and the package

The workflow `compatibility.yml` runs the unit tests with the lowest packages that `composer.json` allows and on PHP 8.6.
On `main` and once a week it also runs them with the newest packages. To run the unit tests with the lowest packages
yourself, use a separate copy of the repository, because this changes `composer.lock`:

```bash
composer update --prefer-lowest && composer test
```

`php scripts/check-package.php` builds the archive of your last commit, checks which files it contains, and installs it
into empty projects: once alone, and once per bridge with only the packages that the bridge needs. Add `--prefer-lowest`
for the lowest versions. After these changes it needs an update:

- New file or folder in the repository root: add it to `.gitattributes` as `export-ignore`, or to `SHIPPED` in the script
  if users need it.
- New optional package: add it to `suggest` and `require-dev`, and to the project of its bridge in the script.

## gRPC messages

`src/Grpc/Internal/Schema.php` is generated from the files in `proto/`. The header comment in
`scripts/generate-grpc-schema.php` explains how to add a call or update the protos.

## Integration tests

CI runs PHP 8.5 on the GitHub runner, with prebuilt Dapr, Redis and Meilisearch containers.
It does not build or upload Docker images. On Linux, you can run the same setup with Docker Compose,
PHP 8.5 (including `mbstring`, `curl`, `zip` and `pcntl`) and Composer installed:

```bash
composer install
composer integration-tests   # runs bash .github/scripts/integration.sh
```

The script uses these local ports, and cleans up its containers and PHP workers when it exits:

| Ports | Used by |
|---|---|
| 3500 to 3503 | HTTP API of the four sidecars |
| 3510 to 3513 | gRPC API of the sidecars |
| 3520 to 3523 | internal gRPC of the sidecars |
| 3530 to 3533 | metrics of the sidecars |
| 3540, 3541 | placement, scheduler |
| 6379, 7700 | Redis, Meilisearch |
| 9502 to 9504 | test app, app of the workflow tests, MCP server of the tests |

Keep new ports below 32768: Linux may give the higher ones to outgoing connections.

The full suite fails if any test is skipped.

The alpha-data tests exercise the in-memory binary store and Meilisearch search/vector components.

## Examples

CI starts every [example](examples/README.md) with the Dapr CLI and checks the result. With `dapr init` done, run the same
locally, all of them or some by name:

```bash
examples/run.sh
examples/run.sh actor workflow
```
