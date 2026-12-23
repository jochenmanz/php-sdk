# Contributing

The architecture and coding conventions are described in [AGENTS.md](AGENTS.md).

## Tests and static analysis

```bash
composer test          # PHPUnit unit tests
composer lint          # Mago linter
composer analyze       # Mago static analysis
composer format        # Mago formatter
composer test:coverage # Writes coverage.xml (requires Xdebug or PCOV)
```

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
| 3500 to 3502 | HTTP API of the three sidecars |
| 3510 to 3512 | gRPC API of the sidecars |
| 3520 to 3522 | internal gRPC of the sidecars |
| 3530 to 3532 | metrics of the sidecars |
| 3540, 3541 | placement, scheduler |
| 6379, 7700 | Redis, Meilisearch |
| 9502, 9503 | test app, app of the workflow tests |

Keep new ports below 32768: Linux may give the higher ones to outgoing connections.

The full suite fails if any test is skipped.

The alpha-data tests exercise the in-memory binary store and Meilisearch search/vector components.

The actor and secrets example jobs use the prebuilt `serversideup/php:8.5-frankenphp` image, pinned
to a tested digest. Prepare their dependencies with `php scripts/update-examples.php`, then start either
example without building an image:

```bash
cd examples/actor # or examples/secrets
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
php test.php
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```
