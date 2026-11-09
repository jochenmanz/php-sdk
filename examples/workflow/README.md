# Dapr Workflow Example

This example demonstrates how to use the Dapr PHP SDK to manage workflows using the HTTP API.

## Features Demonstrated

- Starting a workflow with input data
- Getting workflow status
- Pausing/Resuming workflows
- Raising events on workflows
- Terminating workflows
- Purging workflows

## Prerequisites

- PHP 8.5+
- Dapr CLI
- Docker

## Running the Example

### Using Dapr CLI

1. Start the application with Dapr:
   ```bash
   dapr run --app-id workflow-example --dapr-http-port 3500 -- php index.php
   ```

### Using Docker Compose

1. Start the services:
   ```bash
   docker-compose up
   ```

## API Reference

The workflow API supports the following operations:

| Operation | Method | Endpoint |
|-----------|--------|----------|
| Start | POST | `/v1.0/workflows/dapr/{workflowName}/start` |
| Get Status | GET | `/v1.0/workflows/dapr/{instanceId}` |
| Terminate | POST | `/v1.0/workflows/dapr/{instanceId}/terminate` |
| Pause | POST | `/v1.0/workflows/dapr/{instanceId}/pause` |
| Resume | POST | `/v1.0/workflows/dapr/{instanceId}/resume` |
| Purge | POST | `/v1.0/workflows/dapr/{instanceId}/purge` |
| Raise Event | POST | `/v1.0/workflows/dapr/{instanceId}/raiseEvent/{eventName}` |

## Workflow Status Values

- `RUNNING` - Workflow is currently executing
- `COMPLETED` - Workflow has finished successfully
- `CONTINUED_AS_NEW` - Workflow has restarted with new input
- `FAILED` - Workflow has failed
- `CANCELED` - Workflow has been canceled
- `TERMINATED` - Workflow has been terminated
- `PENDING` - Workflow is pending execution
- `SUSPENDED` - Workflow is suspended
