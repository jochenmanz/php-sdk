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

## Integration tests

CI runs PHP 8.5 and the gRPC extension on the GitHub runner, with prebuilt Dapr, Redis and Meilisearch containers.
It does not build or upload Docker images. On Linux, the same setup can be run with Docker Compose,
PHP 8.5 (including `grpc`, `mbstring`, `curl`, `zip` and `pcntl`) and Composer installed:

```bash
composer install
composer integration-tests   # runs bash .github/scripts/integration.sh
```

The script uses local ports 6379, 7700, 9502, 3500, 3501, 50001, 50002, 50003, 50006 and 50007, and cleans up its containers
and PHP workers when it exits. The full suite fails if any test is skipped.

The alpha-data tests exercise the in-memory binary store and Meilisearch search/vector components. A second sidecar
with a fixed test-only API token checks gRPC authentication and runs an authenticated workflow worker. For a native
local stack, set `DAPR_TEST_BINARY_STORE`, `DAPR_TEST_SEARCH_STORE`, `DAPR_TEST_VECTOR_STORE`,
`DAPR_TEST_AUTH_GRPC_ENDPOINT`, `DAPR_TEST_AUTH_HTTP_URL` and `DAPR_TEST_AUTH_TOKEN` to your configured component
names and the authenticated sidecar's gRPC endpoint, HTTP URL and a made-up test token. Start that sidecar with
`DAPR_API_TOKEN` set to the same token, an actor state store component (`actorStateStore: "true"`), and the
placement and scheduler addresses, because its workflow test needs all three. The compose script supplies these
settings automatically.

The actor and secrets example jobs use the prebuilt `serversideup/php:8.5-frankenphp` image, pinned
to a tested digest. Prepare their dependencies with `php scripts/update-examples.php`, then start either
example without building an image:

```bash
cd examples/actor # or examples/secrets
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
php test.php
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```
