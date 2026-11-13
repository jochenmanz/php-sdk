# Dapr Workflow Worker - Simple Example

This example demonstrates how to run Dapr workflow orchestrators and activities in PHP using a simple HTTP server.

## Architecture

```
┌─────────────────────────────────────────────────────┐
│              Simple HTTP Worker                      │
│  ┌─────────────────────────────────────────────┐   │
│  │  PHP Workflow Definitions                   │   │
│  │  - OrderProcessing workflow                 │   │
│  └─────────────────────────────────────────────┘   │
│                      ▲                              │
│                      │ HTTP                          │
│                      ▼                              │
│  ┌─────────────────────────────────────────────┐   │
│  │  Dapr Sidecar                               │   │
│  │  - State Management                         │   │
│  │  - Service Invocation                       │   │
│  └─────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────┘
```

## Prerequisites

- Docker and Docker Compose

## Quick Start

### Using Docker Compose

```bash
# Build and start the worker
docker compose -f docker-compose.simple.yml up --build

# In another terminal, start a workflow
docker compose -f docker-compose.simple.yml run --rm workflow-client
```

### Local Development

```bash
# Install dependencies
composer install

# Start the worker
php examples/workflow-worker/worker-simple.php

# In another terminal, start a workflow
php examples/workflow-worker/start-workflow-simple.php
```

## Workflows

### OrderProcessing

A simple order processing workflow that:

1. Validates the order
2. Processes payment
3. Ships the order
4. Sends confirmation

**Input:**
```json
{
  "orderId": "order-123",
  "customerId": "customer-456",
  "items": [
    {"productId": "prod-1", "quantity": 2}
  ],
  "total": 99.99
}
```

## Activities

| Activity | Description |
|----------|-------------|
| ValidateOrder | Validates order data |
| ProcessPayment | Processes payment transaction |
| ShipOrder | Creates shipment and tracking |
| SendConfirmation | Sends order confirmation email |

## Testing

### Health Check

```bash
curl http://localhost:8080/health
```

### Execute Workflow

```bash
curl -X POST http://localhost:8080/execute \
  -H "Content-Type: application/json" \
  -d '{
    "workflowName": "OrderProcessing",
    "input": {
      "orderId": "order-123",
      "customerId": "customer-456",
      "items": [{"productId": "prod-1", "quantity": 2}],
      "total": 99.99
    }
  }'
```

## Configuration

### Environment Variables

| Variable | Default | Description |
|----------|---------|-------------|
| `WORKER_HOST` | localhost | Worker hostname |
| `WORKER_PORT` | 8080 | Worker HTTP port |
| `DAPR_HOST` | localhost | Dapr sidecar hostname |
| `DAPR_HTTP_PORT` | 3500 | Dapr sidecar HTTP port |

## Performance

This simple example uses synchronous execution. For production use, consider:

1. FrankenPHP worker mode (see `docker-compose.yml`)
2. gRPC communication with Dapr sidecar
3. Event sourcing for durable execution

## Limitations

1. **No Durability**: Workflows are not persisted
2. **No Replay**: Cannot resume failed workflows
3. **Synchronous**: Blocks during execution
4. **No Timeouts**: No timeout handling

## Further Reading

- [Dapr Workflow Documentation](https://docs.dapr.io/developing-applications/building-blocks/workflow/)
- [Dapr PHP SDK](https://github.com/jochenmanz/dapr-php-sdk)
