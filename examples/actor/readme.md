# Actor Example

A counter actor and a client that calls it, each running next to its own Dapr sidecar:

1. [actor-service](services/actor/index.php): a counter actor that returns the current count or increments it.
2. [client-service](services/client/index.php): a small HTTP API that calls the actor through `ActorProxy`.

## Running the example

Requirements: Docker with Docker Compose, PHP 8.5 and Composer.

The services run the prebuilt `serversideup/php:8.5-frankenphp` image with this directory mounted, so nothing is
built. From the repository root, install the example's dependencies against this checkout of the SDK:

```bash
php scripts/update-examples.php
```

Then start the services from this directory:

```bash
cd examples/actor
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
```

Query an actor (`jq` is optional). This example uses an actor with the ID `hello_world`:

```bash
curl -s http://localhost:8080/method/hello_world/get_count | jq .
curl -s http://localhost:8080/method/hello_world/increment_and_get | jq .
```

`php test.php` runs the same calls and checks the results.

Stop and remove the containers:

```bash
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```

## Without a web server

[worker.php](worker.php) hosts the same actor in a long-running process that receives its calls over a stream. With the
Dapr CLI installed (`dapr init`) and the dependencies from above, run it from the repository root. Its sidecar must not
have an `--app-port`:

```bash
dapr run --app-id counter --dapr-http-port 3500 -- php examples/actor/worker.php
```

In another terminal:

```bash
curl -X POST localhost:3500/v1.0/actors/Counter/hello_world/method/increment_and_get
```

See [Hosting actors without a web server](../../docs/actors.md#hosting-actors-without-a-web-server).
