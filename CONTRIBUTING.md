# Contributing

The architecture and coding conventions are described in [AGENTS.md](AGENTS.md).

## Tests

Simply run `composer test` to run the unit tests. You can lint using `composer lint`.
`composer test:coverage` writes `coverage.xml` and needs Xdebug or PCOV.

## Integration tests

CI runs PHP 8.5 and the gRPC extension on the GitHub runner, with prebuilt Dapr and Redis containers.
It does not build or upload Docker images. On Linux, the same setup can be run with Docker Compose,
PHP 8.5 (including `grpc`, `mbstring`, `curl`, `zip` and `pcntl`) and Composer installed:

```bash
composer install
bash .github/scripts/integration.sh
```

The script uses local ports 6379, 9502, 3500, 50001, 50006 and 50007, and cleans up its containers
and PHP workers when it exits. The full suite fails if any test is skipped.

The actor and secrets example jobs use the prebuilt `serversideup/php:8.5-frankenphp` image, pinned
to a tested digest. Prepare their dependencies with `php scripts/update-examples.php`, then start either
example without building an image:

```bash
cd examples/actor # or examples/secrets
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
php test.php
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```
