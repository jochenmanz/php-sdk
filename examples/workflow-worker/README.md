# Dapr Workflow Worker Example

The PHP CLI worker runs Dapr orchestrators and activities in a long-lived process. Dapr persists workflow history and sends work to the process over gRPC.

## Run with Docker Compose

From this directory, build and start the worker and its sidecar.

```bash
docker compose up --build -d
docker compose logs -f workflow-worker
```

Wait for the worker to connect to Dapr, then start a workflow in another terminal.

```bash
docker compose run --rm workflow-client OrderProcessing
docker compose run --rm workflow-client BatchShipping
docker compose run --rm workflow-client RetryWorkflow
```

The workflow sidecar's HTTP and gRPC ports are published on loopback. Its in-memory state store is disposable. Keep the development components on this private Compose network and use example data.

```bash
docker compose down
```

## Workflows

| Workflow | Behavior |
| --- | --- |
| `OrderProcessing` | Validates an order, simulates payment and shipping, and sends confirmation. |
| `BatchShipping` | Runs one shipping activity per order concurrently. `whenAll()` returns shipments with their input keys. |
| `RetryWorkflow` | Retries an activity that fails on its first two attempts. Each retry uses the same task execution ID. |
| `ApprovalWorkflow` | Waits for an `approval` event. The HTTP lifecycle example sets `waitForFinish` so it can demonstrate termination after sending the event. |

Use the HTTP API to run the approval workflow manually. Copy the returned instance ID into the second command.

```bash
curl --fail-with-body -X POST http://127.0.0.1:3500/v1.0/workflows/dapr/ApprovalWorkflow/start \
  -H 'Content-Type: application/json' -d '{"documentId":"demo-123"}'
curl --fail-with-body -X POST http://127.0.0.1:3500/v1.0/workflows/dapr/INSTANCE_ID/raiseEvent/approval \
  -H 'Content-Type: application/json' -d '{"approved":true}'
```

## Run the PHP worker locally

Install dependencies with `composer install` from the repository root and enable `ext-grpc` in PHP. From this directory, start the sidecar stack and run PHP in a separate terminal.

```bash
docker compose up -d dapr-sidecar
php worker.php
```

The worker and gRPC client use `DAPR_GRPC_ENDPOINT` when set, or `localhost:$DAPR_GRPC_PORT` with port `50001` by default. Both send `DAPR_API_TOKEN` when configured.

## Standalone HTTP simulation (without Dapr)

To test the order-processing logic synchronously without a Dapr sidecar or durable history, use the standalone HTTP simulation (`worker-simple.php` / `start-workflow-simple.php`):

```bash
# With Docker Compose (from this directory):
docker compose -f docker-compose.simple.yml up --build -d
docker compose -f docker-compose.simple.yml run --rm workflow-client
docker compose -f docker-compose.simple.yml down

# Or locally (from the repository root, in two terminals):
php examples/workflow-worker/worker-simple.php
php examples/workflow-worker/start-workflow-simple.php
```

The server listens on `WORKER_BIND_ADDRESS` (default `127.0.0.1`) and `WORKER_PORT` (default `8080`, health check at `/health`). The client uses `WORKER_HOST` (default `127.0.0.1`) and the same port.

See the [SDK workflow guide](../../docs/workflows.md) for durable workflow behavior.
