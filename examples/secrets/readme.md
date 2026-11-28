# Secrets Example

A service that reads secrets from a Dapr secret store and a client that calls it:

1. [secrets-service](services/secrets/index.php) reads the configured secret store and reports whether each secret exists.
2. [client-service](services/client/index.php) invokes the secrets service and returns the presence flags on loopback port 8080.

The secrets come from a local file store, [secrets.json](components/secrets.json).

## Running the example

Requirements: Docker with Docker Compose, PHP 8.5 and Composer.

The services run the prebuilt `serversideup/php:8.5-frankenphp` image with this directory mounted, so nothing is
built. From the repository root, install the example's dependencies against this checkout of the SDK:

```bash
php scripts/update-examples.php
```

Then start the services and call the client (`jq` is optional):

```bash
cd examples/secrets
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
curl -s http://localhost:8080/run | jq .
```

`php test.php` runs the same call and checks the result.

Stop and remove the containers:

```bash
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```
