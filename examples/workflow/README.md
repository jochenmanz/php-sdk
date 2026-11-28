# Dapr HTTP Workflow Example

This CLI example uses the SDK's HTTP client to start an approval workflow, read its status, suspend and resume it, send an event, terminate it, and purge its history. It uses the gRPC worker from [the worker example](../workflow-worker/README.md) to execute the workflow.

## Run with Docker Compose

With Docker Compose 2.20 or newer, start the worker and sidecar from this directory, then run the HTTP client.

```bash
docker compose up --build -d workflow-worker
docker compose run --rm --build workflow
docker compose down
```

Compose includes the worker's stack. The sidecar's state is disposable and its host ports are bound to loopback.

## Run the HTTP client locally

Requires PHP 8.5+ and Composer. Run `composer install` from the repository root, start the worker and sidecar as above, then run `php index.php` from this directory. The client uses `DAPR_HTTP_ENDPOINT` when set and uses the local sidecar on port `3500` by default.

See the [SDK workflow guide](../../docs/workflows.md) for the HTTP methods and workflow statuses.
