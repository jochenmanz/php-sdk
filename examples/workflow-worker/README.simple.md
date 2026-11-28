# Standalone HTTP Workflow Simulation

The worker runs an order-processing callback on one PHP process. It validates the order and simulates payment, shipping, and confirmation. Each request runs synchronously and leaves no durable workflow history.

## Run with Docker Compose

From this directory:

```bash
docker compose -f docker-compose.simple.yml up --build -d
docker compose -f docker-compose.simple.yml run --rm workflow-client
docker compose -f docker-compose.simple.yml down
```

The worker's HTTP port is published on loopback. To check it before stopping the services, use `curl --fail http://127.0.0.1:8080/health`.

## Run locally

Run `composer install` from the repository root, then start the worker and client in separate terminals.

```bash
php examples/workflow-worker/worker-simple.php
php examples/workflow-worker/start-workflow-simple.php
```

The server listens on `WORKER_BIND_ADDRESS` (default `127.0.0.1`) and `WORKER_PORT` (default `8080`). The client uses `WORKER_HOST` (default `127.0.0.1`) and the same port.

For durable execution with a Dapr sidecar, see the [workflow worker example](README.md).
