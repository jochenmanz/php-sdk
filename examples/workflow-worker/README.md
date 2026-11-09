# Dapr Workflow Worker Example

This example demonstrates how to run Dapr workflow orchestrators and activities in PHP using FrankenPHP worker mode.

## Architecture

```
┌─────────────────────────────────────────────────────┐
│              FrankenPHP Worker                       │
│  ┌─────────────────────────────────────────────┐   │
│  │  PHP Workflow Definitions                   │   │
│  │  - OrderProcessing workflow                 │   │
│  │  - ApprovalWorkflow                        │   │
│  │  - RetryWorkflow                           │   │
│  └─────────────────────────────────────────────┘   │
│                      ▲                              │
│                      │ gRPC                          │
│                      ▼                              │
│  ┌─────────────────────────────────────────────┐   │
│  │  Dapr Sidecar                               │   │
│  │  - Workflow Engine                          │   │
│  │  - Event Sourcing                           │   │
│  │  - History Replay                           │   │
│  └─────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────┘
```

## Prerequisites

- Docker and Docker Compose
- PHP 8.5+ with gRPC extension (for local development)
- Dapr CLI (optional, for local development)

## Quick Start

### Using Docker Compose

```bash
# Build and start the worker
docker-compose up --build

# The worker will start listening for workflow requests
```

### Local Development

```bash
# Install dependencies
composer install

# Start the Dapr sidecar
dapr run --app-id workflow-worker --app-protocol grpc --dapr-grpc-port 50001

# Start the worker (in a separate terminal)
frankenphp worker ./worker.php
```

`worker.php` starts the SDK workflow runtime and blocks while it serves work from
the sidecar. The `worker-simple.php` variant is a standalone HTTP demonstration;
it executes registered PHP callbacks directly and does not provide Dapr's durable
workflow guarantees.

## Workflows

### OrderProcessing

A complete order processing workflow that:

1. Validates the order
2. Processes payment
3. Reserves inventory
4. Ships the order
5. Sends confirmation

**Input:**
```json
{
  "orderId": "order-123",
  "customerId": "customer-456",
  "items": [
    {"productId": "prod-1", "quantity": 2},
    {"productId": "prod-2", "quantity": 1}
  ],
  "total": 99.99
}
```

### ApprovalWorkflow

A document approval workflow that:

1. Submits a document for approval
2. Waits for an external approval event (up to 7 days)
3. Processes or rejects based on the approval

**Input:**
```json
{
  "documentId": "doc-789",
  "title": "Q4 Budget Proposal",
  "author": "john.doe@example.com"
}
```

### RetryWorkflow

A workflow with automatic retry logic and exponential backoff:

1. Attempts to execute a failable activity
2. On failure, retries with exponential backoff (1s, 2s, 4s, ...)
3. Stops after max retries

**Input:**
```json
{
  "taskId": "task-123",
  "maxRetries": 3
}
```

## Activities

| Activity | Description |
|----------|-------------|
| ValidateOrder | Validates order data |
| ProcessPayment | Processes payment transaction |
| ReserveInventory | Reserves items in inventory |
| ShipOrder | Creates shipment and tracking |
| SendConfirmation | Sends order confirmation email |
| SubmitForApproval | Submits document for approval |
| ProcessApprovedDocument | Processes approved document |
| RejectDocument | Rejects document with reason |
| FailableActivity | Activity that randomly fails (for testing retries) |

## Testing

### Start a Workflow

```bash
# Start an order processing workflow
curl -X POST http://localhost:3500/v1.0/workflows/dapr/OrderProcessing/start \
  -H "Content-Type: application/json" \
  -d '{
    "orderId": "order-123",
    "customerId": "customer-456",
    "items": [{"productId": "prod-1", "quantity": 2}],
    "total": 49.99
  }'
```

### Get Workflow Status

```bash
# Replace {instanceId} with the actual instance ID
curl http://localhost:3500/v1.0/workflows/dapr/{instanceId}
```

### Raise an Event (for ApprovalWorkflow)

```bash
curl -X POST http://localhost:3500/v1.0/workflows/dapr/{instanceId}/raiseEvent/approval \
  -H "Content-Type: application/json" \
  -d '{
    "approved": true,
    "reason": "Budget approved for Q4"
  }'
```

## Configuration

### Environment Variables

| Variable | Default | Description |
|----------|---------|-------------|
| `DAPR_HOST` | localhost | Dapr sidecar hostname |
| `DAPR_GRPC_PORT` | 50001 | Dapr sidecar gRPC port |
| `APP_ENV` | production | Application environment |

The workflow worker uses gRPC and does not currently propagate `DAPR_API_TOKEN`.

### gRPC Configuration

The worker connects to the Dapr sidecar via gRPC with these default settings:

- Keepalive: 60s interval, 20s timeout
- Max message size: 128MB
- User agent: `dapr-php-sdk/workflow`

## Production Considerations

### Hosting Strategies

The Dapr PHP SDK supports three hosting strategies for workflow applications:

#### 1. HTTP-Only Mode (No Workflow Worker)

For applications that only use HTTP workflow APIs (start, status, terminate, etc.):

```php
<?php
$app = \Dapr\App::create();
$app->get('/start-workflow', function (\Dapr\Client\DaprClient $client) {
    return $client->startWorkflow('MyWorkflow', ['data' => 'value']);
});
$app->start();
```

Use this when:
- You only need to start/manage workflows via HTTP
- Workflow execution happens in separate worker processes
- You don't need gRPC worker capabilities

#### 2. Worker-Only Mode (Workflow Execution)

For dedicated workflow worker processes:

```php
<?php
$runtime = new \Dapr\Workflow\Runtime\WorkflowRuntime();
$runtime->registerWorkflow('MyWorkflow', function (WorkflowContext $ctx, mixed $input) {
    // Workflow logic
});
$runtime->start();
```

Use this when:
- You need to execute workflow orchestrators and activities
- Running in FrankenPHP worker mode or long-lived process
- Separate from your HTTP API server

#### 3. Coordinated Mode (HTTP + Worker)

For applications that handle both HTTP requests and workflow execution:

```php
<?php
// Bootstrap both HTTP app and workflow runtime
$app = \Dapr\App::create();
$runtime = new \Dapr\Workflow\Runtime\WorkflowRuntime();

// Register HTTP routes
$app->get('/start', function () use ($runtime) {
    return ['status' => 'started'];
});

// Register workflows
$runtime->registerWorkflow('MyWorkflow', function (WorkflowContext $ctx, mixed $input) {
    yield $ctx->callActivity('DoSomething', $input);
});

// Run both (implementation depends on hosting environment)
$app->start();
```

Use this when:
- Single process handles both HTTP and workflow execution
- FrankenPHP worker mode with HTTP routes
- Simpler deployment topology

### Memory Management

In FrankenPHP worker mode, the PHP app stays in memory. For long-running workers:

- Monitor memory usage
- Consider restarting workers periodically (e.g., every 1000 requests)
- Use `memory_limit` appropriately

### Error Handling

The worker includes:

- Automatic retry with exponential backoff
- Graceful shutdown on SIGTERM
- Work queue with overflow protection

### Monitoring

The worker logs:

- Workflow execution start/completion
- Activity execution
- Errors and retries
- Worker lifecycle events

## Performance

FrankenPHP worker mode provides:

- **No per-request bootstrapping**: App boots once, stays in memory
- **Persistent connections**: gRPC streams stay open
- **High throughput**: Can process thousands of workflows per second
- **Low latency**: No cold start overhead

## Limitations

1. **gRPC Extension Required**: The `ext-grpc` PHP extension is required
2. **FrankenPHP Required**: Must run in FrankenPHP worker mode
3. **Memory Leaks**: Long-running workers may accumulate memory leaks
4. **Stateless Workers**: Workers are stateless; all state is in Dapr

## Further Reading

- [Dapr Workflow Documentation](https://docs.dapr.io/developing-applications/building-blocks/workflow/)
- [FrankenPHP Documentation](https://frankenphp.dev/)
- [Dapr PHP SDK](https://github.com/dapr/php-sdk)
